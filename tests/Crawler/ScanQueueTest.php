<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\CrawlerContext;
use App\Crawler\Persister;
use App\Crawler\PersistItemProcessor;
use App\Repositories\CrawlerQueueRepository;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use RoachPHP\ItemPipeline\Item;

final class ScanQueueTest extends TestCase
{
    private int $shopId;

    private int $runId;

    private CrawlerQueueRepository $queue;

    protected function setUp(): void
    {
        Database::boot(getenv('TEST_DATABASE_URL')
            ?: 'postgresql://postgres:postgres@localhost:5433/book_scraper_php_test');
        DB::beginTransaction();
        $this->shopId = DB::table('shops')->insertGetId(
            ['name' => 'queue-test', 'base_url' => 'https://queue.test'],
            'id',
        );
        $this->runId = DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId, 'phase' => 'scan', 'status' => 'running',
            'started_at' => Date::now('UTC'), 'urls_processed' => 0, 'items_added' => 0,
            'items_updated' => 0, 'errors_4xx' => 0, 'errors_5xx' => 0, 'error_count' => 0,
        ], 'id');
        $this->queue = new CrawlerQueueRepository;
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function test_enqueued_urls_are_pending_once_and_know_their_discovered_url(): void
    {
        $discoveredId = DB::table('discovered_urls')->insertGetId([
            'shop_id' => $this->shopId, 'url' => 'https://queue.test/a',
            'normalized_url' => 'https://queue.test/a', 'source' => 'sitemap',
            'url_type' => 'unknown', 'fail_count' => 0,
            'first_seen_at' => Date::now('UTC'), 'last_seen_at' => Date::now('UTC'),
        ], 'id');

        $this->queue->enqueue($this->runId, $this->shopId, [
            ['https://queue.test/a', 'https://queue.test/b'],
            ['https://queue.test/a'],
        ]);

        self::assertSame(['https://queue.test/a', 'https://queue.test/b'], $this->queue->pendingRunUrls($this->runId));
        self::assertSame($discoveredId, $this->item('a')->discovered_url_id);
        self::assertNull($this->item('b')->discovered_url_id);
    }

    public function test_a_decided_item_settles_its_queue_row(): void
    {
        $this->queue->enqueue($this->runId, $this->shopId, [[
            'https://queue.test/mug', 'https://queue.test/gone', 'https://queue.test/broken', 'https://queue.test/ąžuolas',
        ]]);
        $context = new CrawlerContext;
        $context->bind(new Persister, $this->shopId, $this->runId, queue: $this->queue);
        $processor = new PersistItemProcessor($context);

        $processor->processItem(new Item(['kind' => 'non_product', 'url' => 'https://queue.test/mug']));
        $processor->processItem(new Item(['kind' => 'unreachable', 'url' => 'https://queue.test/gone', 'http_status' => 404]));
        $processor->processItem(new Item(['kind' => 'book', 'url' => 'https://queue.test/broken', 'parsed' => []]));
        $processor->processItem(new Item([
            'kind' => 'non_product', 'url' => 'https://queue.test/%C4%85%C5%BEuolas', 'queue_url' => 'https://queue.test/ąžuolas',
        ]));

        self::assertSame('done', $this->item('mug')->status);
        self::assertNotNull($this->item('mug')->done_at);
        self::assertSame('failed', $this->item('gone')->status);
        self::assertSame(404, $this->item('gone')->http_status);
        self::assertSame('failed', $this->item('broken')->status);
        self::assertSame('done', $this->item('ąžuolas')->status);
    }

    public function test_a_finished_run_leaves_nothing_pending(): void
    {
        $this->queue->enqueue($this->runId, $this->shopId, [['https://queue.test/flaky', 'https://queue.test/ok']]);
        $this->queue->settle($this->runId, 'https://queue.test/ok', true);

        self::assertSame(1, $this->queue->failUndecided($this->runId));

        self::assertSame('failed', $this->item('flaky')->status);
        self::assertSame('done', $this->item('ok')->status);
    }

    private function item(string $slug): object
    {
        return DB::table('scrape_url_items')
            ->where('run_id', $this->runId)
            ->where('url', "https://queue.test/{$slug}")
            ->sole();
    }
}
