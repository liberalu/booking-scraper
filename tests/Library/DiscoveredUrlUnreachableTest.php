<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Models\Shop;
use App\Services\Crawler\DiscoveredUrlService;
use App\Support\Database;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class DiscoveredUrlUnreachableTest extends TestCase
{
    private static ?Capsule $capsule = null;
    private int $shopId;

    protected function setUp(): void
    {
        self::$capsule ??= Database::boot(
            TestDatabase::dsn(),
        );
        DB::beginTransaction();
        $this->shopId = Shop::firstOrCreate([
            'name' => 'unreachable-test',
        ], [
            'base_url' => 'https://unreachable.test',
        ])->id;
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    #[DataProvider('goneStatuses')]
    public function testThreeMissesDelistTheBookAndA200BringsItBack(int $status): void
    {
        $url = 'https://unreachable.test/gone';
        $bookId = DB::table('shop_books')->insertGetId([
            'shop_id' => $this->shopId,
            'url' => $url,
            'title' => 'Gone',
            'type' => 'book',
            'match_status' => 'unmatched',
            'is_active' => true,
            'in_stock' => true,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ], 'id');
        DB::table('discovered_urls')->insert([
            'shop_id' => $this->shopId,
            'url' => $url,
            'normalized_url' => $url,
            'source' => 'sitemap',
            'url_type' => 'product',
            'fail_count' => 0,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
            'shop_book_id' => $bookId,
        ]);
        $urls = new DiscoveredUrlService();

        $urls->markUnreachable($this->shopId, $url, $status);
        $urls->markUnreachable($this->shopId, $url, $status);
        self::assertTrue((bool) DB::table('shop_books')->where('id', $bookId)->value('is_active'), 'two misses are not yet gone');

        $row = $urls->markUnreachable($this->shopId, $url, $status);
        self::assertNotNull($row);
        self::assertSame('unreachable', $row->url_type);
        self::assertSame($status, $row->last_http_status);
        self::assertTrue(DB::table('shop_books')->where('id', $bookId)->where('is_active', false)->exists());

        $back = $urls->linkToShopBook($this->shopId, $url, $bookId);
        self::assertSame('product', $back->url_type);
        self::assertSame(0, $back->fail_count);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function goneStatuses(): iterable
    {
        yield 'not found' => [404];
        yield 'gone' => [410];
    }

    public function testAProductPageThatStopsBeingAProductCountsAsAMiss(): void
    {
        $url = 'https://unreachable.test/replaced';
        $bookId = DB::table('shop_books')->insertGetId([
            'shop_id' => $this->shopId,
            'url' => $url,
            'title' => 'Replaced',
            'type' => 'book',
            'match_status' => 'unmatched',
            'is_active' => true,
            'in_stock' => true,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ], 'id');
        DB::table('discovered_urls')->insert([
            'shop_id' => $this->shopId,
            'url' => $url,
            'normalized_url' => $url,
            'source' => 'sitemap',
            'url_type' => 'product',
            'fail_count' => 0,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
            'shop_book_id' => $bookId,
        ]);
        $urls = new DiscoveredUrlService();

        $urls->markNonProduct($this->shopId, $url);
        $urls->markNonProduct($this->shopId, $url);
        self::assertSame('product', DB::table('discovered_urls')->where('url', $url)->value('url_type'), 'two misses keep the type');

        $row = $urls->markNonProduct($this->shopId, $url);
        self::assertNotNull($row);
        self::assertSame('unreachable', $row->url_type);
        self::assertFalse((bool) DB::table('shop_books')->where('id', $bookId)->value('is_active'));
    }

    public function testADecisionAboutTheUrlResolvesItsOpenScrapeFailures(): void
    {
        $url = 'https://unreachable.test/failed-once';
        $bookId = DB::table('shop_books')->insertGetId([
            'shop_id' => $this->shopId,
            'url' => $url,
            'title' => 'Failed once',
            'type' => 'book',
            'match_status' => 'unmatched',
            'is_active' => true,
            'in_stock' => true,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ], 'id');
        $urlId = DB::table('discovered_urls')->insertGetId([
            'shop_id' => $this->shopId,
            'url' => $url,
            'normalized_url' => $url,
            'source' => 'sitemap',
            'url_type' => 'product',
            'fail_count' => 0,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
            'shop_book_id' => $bookId,
        ], 'id');
        $runId = DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'scan',
            'status' => 'completed',
            'started_at' => Date::now('UTC'),
            'urls_processed' => 0,
            'items_added' => 0,
            'items_updated' => 0,
            'errors_4xx' => 0,
            'errors_5xx' => 0,
            'error_count' => 0,
        ], 'id');
        $itemId = DB::table('scrape_url_items')->insertGetId([
            'run_id' => $runId,
            'shop_id' => $this->shopId,
            'discovered_url_id' => $urlId,
            'url' => $url,
            'status' => 'failed',
            'created_at' => Date::now('UTC'),
        ], 'id');
        DB::table('scrape_failures')->insert([
            'scrape_url_item_id' => $itemId,
            'run_id' => $runId,
            'shop_id' => $this->shopId,
            'url' => $url,
            'discovered_url_id' => $urlId,
            'error_reason' => 'stuck_in_processing',
            'lifecycle_state' => 'new',
        ]);

        $row = new DiscoveredUrlService()->linkToShopBook($this->shopId, $url, $bookId);

        self::assertNotNull($row->last_checked_at);
        self::assertSame(200, $row->last_http_status);
        self::assertSame('resolved', DB::table('scrape_failures')->where('url', $url)->value('lifecycle_state'));
    }
}
