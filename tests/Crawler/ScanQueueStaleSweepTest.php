<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Repositories\CrawlerQueueRepository;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

final class ScanQueueStaleSweepTest extends TestCase
{
    private static bool $booted = false;

    private int $shopId;

    protected function setUp(): void
    {
        if (! self::$booted) {
            $dsn = getenv('TEST_DATABASE_URL');
            Database::boot(is_string($dsn) && $dsn !== ''
                ? $dsn
                : 'postgresql://postgres:postgres@localhost:5433/book_scraper_php_test');
            self::$booted = true;
        }
        DB::beginTransaction();
        $this->shopId = DB::table('shops')->insertGetId(
            ['name' => 'sweep-test', 'base_url' => 'https://sweep.test'],
            'id'
        );
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    /**
     * A delta scan only visits URLs that are not yet products, so a product whose
     * page stopped persisting (or vanished) was never looked at again: 243 books
     * sat in stale_active for seven weeks. Active books not seen for a fortnight
     * ride along with the delta scan.
     */
    public function test_delta_scan_sweeps_active_products_not_seen_for_a_fortnight(): void
    {
        $this->product('https://sweep.test/fresh', seenDaysAgo: 2);
        $this->product('https://sweep.test/stale', seenDaysAgo: 20);
        $this->product('https://sweep.test/delisted', seenDaysAgo: 40, active: false);
        $this->url('https://sweep.test/never-scanned', 'unknown');

        $urls = (new CrawlerQueueRepository)->scanUrls($this->shopId, 'delta', 100);

        sort($urls);
        self::assertSame(['https://sweep.test/never-scanned', 'https://sweep.test/stale'], $urls);
    }

    public function test_full_scan_still_takes_everything(): void
    {
        $this->product('https://sweep.test/fresh', seenDaysAgo: 2);
        $this->product('https://sweep.test/stale', seenDaysAgo: 20);

        self::assertCount(2, (new CrawlerQueueRepository)->scanUrls($this->shopId, 'full', 100));
    }

    private function product(string $url, int $seenDaysAgo, bool $active = true): void
    {
        $seen = Date::now('UTC')->subDays($seenDaysAgo);
        $bookId = DB::table('shop_books')->insertGetId([
            'shop_id' => $this->shopId,
            'url' => $url,
            'title' => 'Book',
            'type' => 'book',
            'match_status' => 'unmatched',
            'is_active' => $active,
            'in_stock' => true,
            'first_seen_at' => $seen,
            'last_seen_at' => $seen,
        ], 'id');
        $this->url($url, 'product', $bookId, $seen);
    }

    private function url(string $url, string $type, ?int $bookId = null, mixed $checkedAt = null): void
    {
        DB::table('discovered_urls')->insert([
            'shop_id' => $this->shopId,
            'url' => $url,
            'normalized_url' => $url,
            'source' => 'sitemap',
            'url_type' => $type,
            'fail_count' => 0,
            'last_checked_at' => $checkedAt,
            'first_seen_at' => Date::now('UTC')->subDays(60),
            'last_seen_at' => Date::now('UTC'),
            'shop_book_id' => $bookId,
        ]);
    }
}
