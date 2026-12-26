<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\DiscoverSpider;
use App\Crawler\Discovery\GraphQlUrls;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;

final class GraphQlSubdivisionTest extends TestCase
{
    private const string BASE = 'https://www.pegasas.lt';

    public function testAFailedPageIsRefetchedAsFiveSmallerOnes(): void
    {
        $requests = $this->requestsFor($this->spider(), page: 3, pageSize: 50, depth: 0);

        self::assertCount(6, $requests);
        self::assertSame(
            [11, 12, 13, 14, 15],
            array_map(static fn (array $r): int => $r['page'], array_slice($requests, 0, 5)),
        );
        foreach (array_slice($requests, 0, 5) as $sub) {
            self::assertSame(10, $sub['page_size']);
            self::assertSame(1, $sub['subdivision_depth']);
        }

        self::assertSame(4, $requests[5]['page']);
        self::assertSame(50, $requests[5]['page_size']);
        self::assertSame(0, $requests[5]['subdivision_depth']);
    }

    public function testTheSubPagesCoverExactlyTheFailedRange(): void
    {
        $requests = $this->requestsFor($this->spider(), page: 3, pageSize: 50, depth: 0);
        $subs = array_slice($requests, 0, 5);

        $first = ($subs[0]['page'] - 1) * $subs[0]['page_size'];
        $last = $subs[4]['page'] * $subs[4]['page_size'];
        self::assertSame(100, $first);
        self::assertSame(150, $last);
    }

    public function testAnAlreadySubdividedPageIsNotSplitAgain(): void
    {

        self::assertSame([], $this->requestsFor($this->spider(), page: 12, pageSize: 10, depth: 1));
    }

    public function testTheMaxPagesCapStopsTheFollowUpPage(): void
    {
        $requests = $this->requestsFor(
            $this->spider([
                'max_pages' => 3,
            ]),
            page: 3,
            pageSize: 50,
            depth: 0,
        );

        self::assertCount(5, $requests);
    }

    public function testACoarseFactorStillYieldsAtLeastTwoSubPages(): void
    {
        $requests = $this->requestsFor(
            $this->spider([
                'subdivide_factor' => 1,
            ]),
            page: 2,
            pageSize: 50,
            depth: 0,
        );

        self::assertCount(3, $requests);
        self::assertSame(25, $requests[0]['page_size']);
        self::assertSame([3, 4], [$requests[0]['page'], $requests[1]['page']]);
    }

    public function testAFailureAfterTheUpfrontEnqueueDoesNotFetchTheNextPageTwice(): void
    {
        $spider = $this->spider();
        $fixture = (string) file_get_contents(__DIR__ . '/../fixtures/pegasas_graphql_category.json');

        $upfront = $this->requestsFor($spider, page: 1, pageSize: 50, depth: 0, status: 200, body: $fixture);
        self::assertSame(2, $upfront[0]['page'], 'page 1 enqueues the remaining pages');
        self::assertSame(273, $upfront[count($upfront) - 1]['page'], 'ceil(13602 / 50)');

        $afterFailure = $this->requestsFor($spider, page: 3, pageSize: 50, depth: 0);
        self::assertCount(5, $afterFailure, 'only the five sub-pages; page 4 is already queued');
        foreach ($afterFailure as $sub) {
            self::assertSame(1, $sub['subdivision_depth']);
        }
    }

    public function testAFailingFirstPageStillLearnsTheTotalFromItsSubPages(): void
    {
        $spider = $this->spider();
        $fixture = (string) file_get_contents(__DIR__ . '/../fixtures/pegasas_graphql_category.json');

        $subdivided = $this->requestsFor($spider, page: 1, pageSize: 50, depth: 0);
        self::assertSame([1, 2, 3, 4, 5], array_map(static fn (array $r): int => $r['page'], $subdivided));
        self::assertSame([1, 1, 1, 1, 1], array_map(static fn (array $r): int => $r['subdivision_depth'], $subdivided), 'no blind page 2 while the total is unknown');

        $fromSubPage = $this->requestsFor($spider, page: 1, pageSize: 10, depth: 1, status: 200, body: $fixture);
        self::assertSame(2, $fromSubPage[0]['page']);
        self::assertSame(50, $fromSubPage[0]['page_size']);
        self::assertSame(273, $fromSubPage[count($fromSubPage) - 1]['page']);

        self::assertSame([], $this->requestsFor($spider, page: 2, pageSize: 10, depth: 1, status: 200, body: $fixture), 'the total is learned once');
    }

    public function testA2xxResponseIsParsedRatherThanSubdivided(): void
    {

        self::assertSame(
            [],
            $this->requestsFor($this->spider(), page: 3, pageSize: 50, depth: 0, status: 200),
        );
    }

    #[Group('db')]
    public function testEachSubdivisionIsRecordedOnTheRunTimeline(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();

        try {
            $shopId = Typed::int(DB::table('shops')->where('name', 'subdivide-test')->value('id')
                ?? DB::table('shops')->insertGetId(
                    [
                        'name' => 'subdivide-test',
                        'base_url' => 'https://subdivide.test',
                    ],
                    'id',
                ));
            $runId = DB::table('scrape_runs')->insertGetId([
                'shop_id' => $shopId,
                'phase' => 'discover_graphql',
                'status' => 'running',
                'started_at' => Date::now('UTC'),
                'urls_processed' => 0,
                'items_added' => 0,
                'items_updated' => 0,
                'errors_4xx' => 0,
                'errors_5xx' => 0,
                'error_count' => 0,
            ], 'id');

            $this->requestsFor(
                $this->spider([
                    'run_id' => $runId,
                ]),
                page: 3,
                pageSize: 50,
                depth: 0,
            );

            $event = DB::table('scrape_run_events')
                ->where('run_id', $runId)
                ->where('event_type', 'subdivided')
                ->sole();
            $payload = Typed::json(Typed::string($event->payload));

            self::assertEquals([
                'outcome' => 'subdivided',
                'page' => 3,
                'page_size' => 50,
                'depth' => 0,
                'http_status' => 503,
                'sub_count' => 5,
                'sub_size' => 10,
            ], $payload);

            $this->requestsFor(
                $this->spider([
                    'run_id' => $runId,
                ]),
                page: 12,
                pageSize: 10,
                depth: 1,
            );
            $failed = Typed::row(DB::table('scrape_run_events')
                ->where('run_id', $runId)
                ->where('event_type', 'subdivided')
                ->orderByDesc('id')
                ->first());
            self::assertSame(
                'micro_range_failed',
                Typed::json(Typed::string($failed->payload))['outcome'],
            );
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param array<string, int> $context
     */
    private function spider(array $context = []): DiscoverSpider
    {
        $spider = new DiscoverSpider();
        $spider->withContext($context + [
            'shop' => 'pegasas',
            'strategy' => 'graphql',
            'base_url' => self::BASE,
            'category_ids' => ['5107', '5125'],
            'page_size' => 50,
            'subdivide_factor' => 5,
            'subdivide_min_page_size' => 1,
        ]);

        return $spider;
    }

    /**
     * @return list<array{page: int, page_size: int, subdivision_depth: int}>
     */
    private function requestsFor(
        DiscoverSpider $spider,
        int $page,
        int $pageSize,
        int $depth,
        int $status = 503,
        string $body = '',
    ): array {
        $url = GraphQlUrls::buildPageUrl(self::BASE, ['5107', '5125'], $pageSize, $page, $depth);
        $request = new Request('GET', $url, $spider->parse(...), [
            'page' => $page,
        ]);
        $response = new Response(new \Nyholm\Psr7\Response($status, [], $body), $request);

        $out = [];
        foreach ($spider->parse($response) as $result) {
            $value = $result->value();
            if ($value instanceof Request) {
                $out[] = GraphQlUrls::parsePageUrl($value->getUri());
            }
        }

        return $out;
    }
}
