<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\ActivityExtension;
use App\Crawler\CrawlerContext;
use App\Crawler\Persister;
use App\Crawler\PersistItemProcessor;
use App\Crawler\ScanSpider;
use App\Repositories\CrawlerQueueRepository;
use App\Runs\ResumePolicy;
use App\Support\Database;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RoachPHP\Events\RequestSending;
use RoachPHP\Http\Response;
use RoachPHP\ItemPipeline\ItemInterface;
use Tests\Support\TestDatabase;

final class ScanQueueTest extends TestCase
{
    private const string PEGASAS_URL = 'https://www.pegasas.lt/queue-test-knyga-99999999';

    private static bool $booted = false;
    private int $shopId;
    private int $runId;
    private CrawlerQueueRepository $queue;

    protected function setUp(): void
    {
        if (!self::$booted) {
            Database::boot(TestDatabase::dsn());
            self::$booted = true;
        }
        DB::beginTransaction();

        $this->queue = new CrawlerQueueRepository();
        $this->shopId = DB::table('shops')->insertGetId([
            'name' => 'queue-test',
            'base_url' => 'https://queue.test',
        ], 'id');
        $this->runId = DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'scan',
            'status' => 'running',
            'started_at' => Date::now('UTC'),
            'urls_processed' => 0,
            'items_added' => 0,
            'items_updated' => 0,
            'errors_4xx' => 0,
            'errors_5xx' => 0,
            'error_count' => 0,
        ], 'id');
        DB::table('discovered_urls')->insert([
            'shop_id' => $this->shopId,
            'url' => 'https://queue.test/known',
            'normalized_url' => 'https://queue.test/known',
            'url_type' => 'unknown',
            'source' => 'sitemap',
            'fail_count' => 0,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ]);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testEnqueueCreatesPendingRowsLinkedToDiscoveredUrlsOnce(): void
    {
        $urls = ['https://queue.test/known', 'https://queue.test/explicit'];

        self::assertSame(2, $this->queue->enqueue($this->runId, $this->shopId, $urls));
        self::assertSame(0, $this->queue->enqueue($this->runId, $this->shopId, $urls), 'idempotent on (run, url)');

        $rows = DB::table('scrape_url_items')->where('run_id', $this->runId)->orderBy('id')->get();
        self::assertCount(2, $rows);
        self::assertSame('pending', $rows[0]->status);
        self::assertSame('unknown', $rows[0]->url_type);
        self::assertNotNull($rows[0]->discovered_url_id, 'a discovered URL is linked to its queue row');
        self::assertNull($rows[1]->discovered_url_id, 'an explicit URL has no discovered row to link');
        self::assertSame('product', $rows[1]->url_type);
        self::assertSame($urls, $this->queue->pendingRunUrls($this->runId));
    }

    public function testClaimingMarksRowsProcessingAndCountsTheAttempt(): void
    {
        $this->queue->enqueue($this->runId, $this->shopId, ['https://queue.test/a', 'https://queue.test/b']);

        self::assertSame(1, $this->queue->claim($this->runId, ['https://queue.test/a']));

        $row = DB::table('scrape_url_items')->where('url', 'https://queue.test/a')->sole();
        self::assertSame('processing', $row->status);
        self::assertSame(1, $row->attempts);
        self::assertNotNull($row->claimed_at);
        self::assertSame(['https://queue.test/b'], $this->queue->pendingRunUrls($this->runId));
    }

    public function testAUrlIsClaimedWhenItsRequestIsSentNotWithItsBatch(): void
    {
        $urls = ['https://vaga.lt/first', 'https://vaga.lt/second'];
        $this->queue->enqueue($this->runId, $this->shopId, $urls);
        $context = new CrawlerContext();
        $context->bind(new Persister(), $this->shopId, $this->runId);

        $spider = new ScanSpider($context);
        $spider->withContext([
            'shop' => 'vaga',
            'base_url' => 'https://vaga.lt',
            'urls' => $urls,
        ]);

        (new ActivityExtension($context))->onRequestSending(new RequestSending($spider->getInitialRequests()[0]));

        $statuses = DB::table('scrape_url_items')->where('run_id', $this->runId)->pluck('status', 'url')->all();
        self::assertEquals([
            $urls[0] => 'processing',
            $urls[1] => 'pending',
        ], $statuses);
    }

    public function testAFetchedUrlIsDoneAndCannotBeReopened(): void
    {
        $this->queue->enqueue($this->runId, $this->shopId, ['https://queue.test/a']);
        $this->queue->claim($this->runId, ['https://queue.test/a']);

        self::assertTrue($this->queue->markDone($this->runId, 'https://queue.test/a', 200, 4096));
        self::assertFalse($this->queue->markDone($this->runId, 'https://queue.test/a', 200, 4096));

        $row = DB::table('scrape_url_items')->where('url', 'https://queue.test/a')->sole();
        self::assertSame('done', $row->status);
        self::assertSame(200, $row->http_status);
        self::assertSame(4096, $row->response_bytes);
        self::assertNotNull($row->done_at);
    }

    public function testAFailedUrlRecordsAScrapeFailureEvent(): void
    {
        $this->queue->enqueue($this->runId, $this->shopId, ['https://queue.test/known']);
        $this->queue->claim($this->runId, ['https://queue.test/known']);

        self::assertTrue($this->queue->markFailed($this->runId, 'https://queue.test/known', 'http_404', 404, 'HTTP 404'));

        $row = DB::table('scrape_url_items')->where('url', 'https://queue.test/known')->sole();
        self::assertSame('failed', $row->status);
        self::assertSame(404, $row->http_status);

        $failure = DB::table('scrape_failures')->where('run_id', $this->runId)->sole();
        self::assertSame($row->id, $failure->scrape_url_item_id);
        self::assertSame($row->discovered_url_id, $failure->discovered_url_id);
        self::assertSame('http_404', $failure->error_reason);
        self::assertSame(404, $failure->http_status);
        self::assertSame('new', $failure->lifecycle_state);
    }

    public function testAPersistErrorAfterASuccessfulFetchStillFailsTheRow(): void
    {
        $this->queue->enqueue($this->runId, $this->shopId, ['https://queue.test/a']);
        $this->queue->markDone($this->runId, 'https://queue.test/a', 200, 10);

        self::assertTrue($this->queue->markFailed($this->runId, 'https://queue.test/a', 'persist_error', null, 'boom'));
        self::assertSame('failed', DB::table('scrape_url_items')->where('url', 'https://queue.test/a')->value('status'));
    }

    public function testAnAbortedRowIsNotResurrectedByALateResponse(): void
    {
        $this->queue->enqueue($this->runId, $this->shopId, ['https://queue.test/a']);
        DB::table('scrape_url_items')->where('run_id', $this->runId)->update([
            'status' => 'failed',
        ]);

        self::assertFalse($this->queue->markDone($this->runId, 'https://queue.test/a', 200, 10));
        self::assertFalse($this->queue->markFailed($this->runId, 'https://queue.test/a', 'http_500', 500));
        self::assertSame(0, DB::table('scrape_failures')->where('run_id', $this->runId)->count());
    }

    public function testAStalledRunWithPendingRowsIsWhatTheWatchdogResumes(): void
    {
        $this->queue->enqueue($this->runId, $this->shopId, ['https://queue.test/a', 'https://queue.test/b']);
        $this->queue->markDone($this->runId, 'https://queue.test/a', 200, 10);
        DB::table('scrape_runs')->where('id', $this->runId)->update([
            'status' => 'failed',
            'close_reason' => 'stall_timeout',
            'resumable_after_failure' => true,
        ]);

        $policy = new ResumePolicy(3);
        self::assertSame($this->runId, $policy->findResumable($this->shopId, 'scan')?->id);
        self::assertSame($this->runId, $policy->findResumableById($this->runId, $this->shopId, 'scan')?->id);

        $this->queue->markDone($this->runId, 'https://queue.test/b', 200, 10);
        self::assertNull($policy->findResumable($this->shopId, 'scan'), 'nothing pending, nothing to resume');
    }

    public function testAnHttpErrorFailsTheRowOfTheUrlThatWasQueuedWithoutCountingTowardsDelisting(): void
    {
        $url = 'https://vaga.lt/miško-x';
        DB::table('discovered_urls')->insert([
            'shop_id' => $this->shopId,
            'url' => $url,
            'normalized_url' => $url,
            'source' => 'sitemap',
            'url_type' => 'product',
            'fail_count' => 0,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ]);
        $this->queue->enqueue($this->runId, $this->shopId, [$url]);
        $context = new CrawlerContext();
        $context->bind(new Persister(), $this->shopId, $this->runId);

        $spider = new ScanSpider($context);
        $spider->withContext([
            'shop' => 'vaga',
            'urls' => [$url],
            'base_url' => 'https://vaga.lt',
        ]);

        $request = $spider->getInitialRequests()[0];

        iterator_to_array($spider->parse(new Response(new PsrResponse(403, [], 'blocked'), $request)), false);

        $item = DB::table('scrape_url_items')->where('run_id', $this->runId)->sole();
        self::assertSame('failed', $item->status);
        self::assertSame(403, $item->http_status);
        self::assertSame(0, DB::table('discovered_urls')->where('shop_id', $this->shopId)->where('url', $url)->value('fail_count'));
        self::assertSame(1, $context->tally()['failed']);
    }

    public function testAVanishedPageCountsOnceAndFailsItsRow(): void
    {
        $url = 'https://vaga.lt/dingo';
        DB::table('discovered_urls')->insert([
            'shop_id' => $this->shopId,
            'url' => $url,
            'normalized_url' => $url,
            'source' => 'sitemap',
            'url_type' => 'product',
            'fail_count' => 0,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ]);
        $this->queue->enqueue($this->runId, $this->shopId, [$url]);
        $context = new CrawlerContext();
        $context->bind(new Persister(), $this->shopId, $this->runId);

        $spider = new ScanSpider($context);
        $spider->withContext([
            'shop' => 'vaga',
            'urls' => [$url],
            'base_url' => 'https://vaga.lt',
        ]);

        $request = $spider->getInitialRequests()[0];

        foreach ($spider->parse(new Response(new PsrResponse(404, [], ''), $request)) as $result) {
            $item = $result->value();
            self::assertInstanceOf(ItemInterface::class, $item);
            (new PersistItemProcessor($context))->processItem($item);
        }

        self::assertSame('failed', DB::table('scrape_url_items')->where('run_id', $this->runId)->value('status'));
        self::assertSame(1, DB::table('discovered_urls')->where('shop_id', $this->shopId)->where('url', $url)->value('fail_count'));
        self::assertSame(1, $context->tally()['failed']);
    }

    public function testADelistedProductIsAMissButNotAnError(): void
    {
        $context = $this->scanPegasas('{"data":{"products":{"items":[]}}}');

        self::assertSame(1, DB::table('discovered_urls')->where('url', self::PEGASAS_URL)->value('fail_count'));
        self::assertSame(0, $context->tally()['failed']);
        self::assertSame(0, $context->issues()->count());
    }

    #[DataProvider('graphqlErrors')]
    public function testAGraphqlErrorIsAnErrorAndDoesNotCountTowardsDelisting(string $body): void
    {
        $context = $this->scanPegasas($body);

        self::assertSame(0, DB::table('discovered_urls')->where('url', self::PEGASAS_URL)->value('fail_count'));
        self::assertSame(1, $context->tally()['failed']);
        self::assertSame(['empty_response'], array_column($context->issues()->drain(), 'issue'));
    }

    /**
     * @return Iterator<string, array{string}>
     */
    public static function graphqlErrors(): Iterator
    {
        yield 'no data' => ['{"errors":[{"message":"Internal server error"}],"data":null}'];
        yield 'no products' => ['{"data":{"products":null}}'];
        yield 'an empty list next to an error' => ['{"errors":[{"message":"x"}],"data":{"products":{"items":[]}}}'];
        yield 'a long error' => ['{"errors":[{"message":"' . str_repeat('x', 2000) . '"}]}'];
    }

    private function scanPegasas(string $body): CrawlerContext
    {
        DB::table('discovered_urls')->insert([
            'shop_id' => $this->shopId,
            'url' => self::PEGASAS_URL,
            'normalized_url' => self::PEGASAS_URL,
            'source' => 'sitemap',
            'url_type' => 'product',
            'fail_count' => 0,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ]);
        $context = new CrawlerContext();
        $context->bind(new Persister(), $this->shopId, $this->runId);

        $spider = new ScanSpider($context);
        $spider->withContext([
            'shop' => 'pegasas',
            'urls' => [self::PEGASAS_URL],
            'base_url' => 'https://www.pegasas.lt',
        ]);

        $request = $spider->getInitialRequests()[0];

        foreach ($spider->parse(new Response(new PsrResponse(200, [], $body), $request)) as $result) {
            $item = $result->value();
            self::assertInstanceOf(ItemInterface::class, $item);
            (new PersistItemProcessor($context))->processItem($item);
        }

        return $context;
    }
}
