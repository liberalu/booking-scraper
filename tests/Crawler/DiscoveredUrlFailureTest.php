<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Repositories\DiscoveredUrlRepository;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class DiscoveredUrlFailureTest extends TestCase
{
    private static bool $booted = false;
    private int $shopId;
    private DiscoveredUrlRepository $urls;

    protected function setUp(): void
    {
        if (!self::$booted) {
            Database::boot(TestDatabase::dsn());
            self::$booted = true;
        }
        DB::beginTransaction();
        $this->urls = new DiscoveredUrlRepository();
        $this->shopId = DB::table('shops')->insertGetId([
            'name' => 'fail-count-test',
            'base_url' => 'https://fail.test',
        ], 'id');
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testTheThirdFailureRetiresTheUrlAndDeactivatesItsBook(): void
    {
        $url = 'https://fail.test/gone';
        $bookId = $this->plantBook($url);
        $this->plant($url, 'product', $bookId);

        $this->urls->recordFetchFailure($this->shopId, $url, 404);
        $this->urls->recordFetchFailure($this->shopId, $url, 404);

        $row = DB::table('discovered_urls')->where('url', $url)->sole();
        self::assertSame(2, $row->fail_count);
        self::assertSame('product', $row->url_type, 'two failures are not yet a verdict');
        self::assertSame(404, $row->last_http_status);

        $this->urls->recordFetchFailure($this->shopId, $url, 404);
        $row = DB::table('discovered_urls')->where('url', $url)->sole();
        self::assertSame(3, $row->fail_count);
        self::assertSame('unreachable', $row->url_type);
        self::assertFalse((bool) DB::table('shop_books')->where('id', $bookId)->value('is_active'));
        self::assertNotNull(DB::table('shop_books')->where('id', $bookId)->value('inactive_since'));
    }

    public function testANonProductIsNeverPromotedToUnreachable(): void
    {
        $url = 'https://fail.test/category';
        $this->plant($url, 'non_product');

        foreach (range(1, 4) as $_) {
            $this->urls->recordFetchFailure($this->shopId, $url, 500);
        }

        self::assertSame('non_product', DB::table('discovered_urls')->where('url', $url)->value('url_type'));
    }

    public function testASuccessfulScrapeClearsTheFailureStreak(): void
    {
        $url = 'https://fail.test/back';
        $bookId = $this->plantBook($url);
        $this->plant($url, 'product', $bookId);
        foreach (range(1, 3) as $_) {
            $this->urls->recordFetchFailure($this->shopId, $url, 410);
        }
        self::assertSame('unreachable', DB::table('discovered_urls')->where('url', $url)->value('url_type'));

        $this->urls->linkToShopBook($this->shopId, $url, $bookId);

        $row = DB::table('discovered_urls')->where('url', $url)->sole();
        self::assertSame(0, $row->fail_count);
        self::assertSame('product', $row->url_type);
        self::assertSame(200, $row->last_http_status);
    }

    #[TestWith([503])]
    #[TestWith([403])]
    #[TestWith([null])]
    public function testAnOutageNeverDelistsABook(?int $httpStatus): void
    {
        $url = 'https://fail.test/outage';
        $bookId = $this->plantBook($url);
        $this->plant($url, 'product', $bookId);

        foreach (range(1, 4) as $_) {
            $this->urls->recordFetchFailure($this->shopId, $url, $httpStatus);
        }

        $row = DB::table('discovered_urls')->where('url', $url)->sole();
        self::assertSame(4, $row->fail_count, 'a URL that keeps failing is still scanned less often');
        self::assertSame($httpStatus, $row->last_http_status);
        self::assertSame('product', $row->url_type);
        self::assertTrue((bool) DB::table('shop_books')->where('id', $bookId)->value('is_active'));
    }

    #[TestWith([503])]
    #[TestWith([null])]
    public function testOnlyMissesInARowDelistABook(?int $outage): void
    {
        $url = 'https://fail.test/outage-then-gone';
        $bookId = $this->plantBook($url);
        $this->plant($url, 'product', $bookId);

        $this->urls->recordFetchFailure($this->shopId, $url, 404);
        $this->urls->recordFetchFailure($this->shopId, $url, $outage);
        $this->urls->recordFetchFailure($this->shopId, $url, 404);
        $this->urls->markUnreachable($this->shopId, $url, 404);
        self::assertTrue($this->isActive($bookId));

        $this->urls->markUnreachable($this->shopId, $url, 404);
        self::assertFalse($this->isActive($bookId));
    }

    public function testAnUnknownUrlIsIgnored(): void
    {
        self::assertNull($this->urls->recordFetchFailure($this->shopId, 'https://fail.test/never-seen', 404));
    }

    private function plant(string $url, string $type, ?int $shopBookId = null): int
    {
        return DB::table('discovered_urls')->insertGetId([
            'shop_id' => $this->shopId,
            'url' => $url,
            'normalized_url' => $url,
            'url_type' => $type,
            'source' => 'sitemap',
            'fail_count' => 0,
            'shop_book_id' => $shopBookId,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ], 'id');
    }

    /**
     * @phpstan-impure
     */
    private function isActive(int $bookId): bool
    {
        return (bool) DB::table('shop_books')->where('id', $bookId)->value('is_active');
    }

    private function plantBook(string $url): int
    {
        return DB::table('shop_books')->insertGetId([
            'shop_id' => $this->shopId,
            'url' => $url,
            'title' => 'A book',
            'type' => 'book',
            'match_status' => 'unmatched',
            'is_active' => true,
            'in_stock' => true,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ], 'id');
    }
}
