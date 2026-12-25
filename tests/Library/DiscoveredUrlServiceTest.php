<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Models\DiscoveredUrl;
use App\Models\ScrapeRun;
use App\Models\Shop;
use App\Models\ShopBook;
use App\Repositories\DiscoveredUrlRepository;
use App\Services\Crawler\DiscoveredUrlService;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class DiscoveredUrlServiceTest extends TestCase
{
    private const string URL = 'https://discovered-url-test.test/a';

    private int $shopId;
    private int $runId;
    private DiscoveredUrlService $urls;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $this->shopId = Shop::firstOrCreate([
            'name' => 'discovered-url-test',
        ], [
            'base_url' => 'https://discovered-url-test.test',
        ])->id;
        $this->runId = ScrapeRun::create([
            'shop_id' => $this->shopId,
            'phase' => 'scan',
            'status' => 'running',
        ])->id;
        $this->urls = new DiscoveredUrlService();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    #[DataProvider('typeTransitions')]
    public function testLinkingSettlesTheUrlType(string $before, bool $isPartial, string $after): void
    {
        $this->discovered($before);

        $this->urls->linkToShopBook($this->shopId, self::URL, $this->shopBook('b'), isPartial: $isPartial);

        self::assertSame($after, $this->row()->url_type);
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function typeTransitions(): iterable
    {
        yield 'unknown, complete' => ['unknown', false, 'product'];
        yield 'unknown, partial' => ['unknown', true, 'product_partial'];
        yield 'unreachable, complete' => ['unreachable', false, 'product'];
        yield 'unreachable, partial' => ['unreachable', true, 'product_partial'];
        yield 'partial, complete' => ['product_partial', false, 'product'];
        yield 'partial, still partial' => ['product_partial', true, 'product_partial'];
        yield 'non-product, complete' => ['non_product', false, 'product'];
        yield 'non-product, partial' => ['non_product', true, 'non_product'];
        yield 'product, partial' => ['product', true, 'product'];
    }

    public function testABookPageOverrulesAnEarlierNonProductVerdict(): void
    {
        $this->discovered('non_product');

        $this->urls->linkToShopBook($this->shopId, self::URL, $this->shopBook('b'), isPartial: true, isConfirmedBook: true);

        self::assertSame('product_partial', $this->row()->url_type);
    }

    public function testLinkingMovesTheUrlToTheGivenBookAndRun(): void
    {
        $this->discovered('product', $this->shopBook('old'));
        $bookId = $this->shopBook('new');

        $this->urls->linkToShopBook($this->shopId, self::URL, $bookId, $this->runId);
        self::assertSame($bookId, $this->row()->shop_book_id);
        self::assertSame($this->runId, $this->row()->last_seen_run_id);

        $this->urls->linkToShopBook($this->shopId, self::URL, $bookId);
        self::assertSame($this->runId, $this->row()->last_seen_run_id, 'a link outside a run keeps the last known one');
    }

    public function testLinkingAnUnseenUrlRecordsASuccessfulFetch(): void
    {
        $failure = $this->openFailure(self::URL);
        $bookId = $this->shopBook('b');

        $this->urls->linkToShopBook($this->shopId, self::URL, $bookId, $this->runId);

        $row = $this->row();
        self::assertSame(200, $row->last_http_status);
        self::assertSame($bookId, $row->shop_book_id);
        self::assertSame($this->runId, $row->last_seen_run_id);
        self::assertSame('resolved', $this->failureState($failure));
    }

    public function testFailuresAreResolvedUnderBothSpellingsOfTheUrl(): void
    {
        $raw = self::URL . '/?utm_source=x';
        $asFetched = $this->openFailure($raw);
        $normalized = $this->openFailure(self::URL);
        $other = $this->openFailure(self::URL . 'bc');

        self::assertSame(2, (new DiscoveredUrlRepository())->resolveOpenFailures($this->shopId, $raw));
        self::assertSame('resolved', $this->failureState($asFetched));
        self::assertSame('resolved', $this->failureState($normalized));
        self::assertSame('new', $this->failureState($other));
    }

    public function testAProductPageThatIsNoLongerOneIsClassified(): void
    {
        $this->discovered('product');

        $this->urls->markNonProduct($this->shopId, self::URL, $this->runId);

        $row = $this->row();
        self::assertSame(1, $row->fail_count);
        self::assertSame(200, $row->last_http_status);
        self::assertSame($this->runId, $row->last_seen_run_id);
        self::assertEquals([(object) [
            'book_score' => 0,
            'is_book_product' => false,
            'reasons' => '[]',
        ]], DB::table('url_classifications')
            ->where('discovered_url_id', $row->id)
            ->get(['book_score', 'is_book_product', 'reasons'])
            ->all());
    }

    public function testRetiringAUrlResolvesItsFailures(): void
    {
        $this->discovered('product');
        $failure = $this->openFailure(self::URL);

        $this->urls->markUnreachable($this->shopId, self::URL, 404, $this->runId);
        $this->urls->markUnreachable($this->shopId, self::URL, 404);
        self::assertSame('new', $this->failureState($failure));
        self::assertSame($this->runId, $this->row()->last_seen_run_id);

        $this->urls->markUnreachable($this->shopId, self::URL, 404);
        self::assertSame('resolved', $this->failureState($failure));
    }

    private function discovered(string $type, ?int $shopBookId = null): void
    {
        DiscoveredUrl::create([
            'shop_id' => $this->shopId,
            'url' => self::URL,
            'normalized_url' => self::URL,
            'source' => 'sitemap',
            'url_type' => $type,
            'shop_book_id' => $shopBookId,
        ]);
    }

    private function row(): DiscoveredUrl
    {
        return DiscoveredUrl::where('shop_id', $this->shopId)->where('normalized_url', self::URL)->firstOrFail();
    }

    private function shopBook(string $slug): int
    {
        return ShopBook::create([
            'shop_id' => $this->shopId,
            'url' => "https://discovered-url-test.test/book/{$slug}",
            'title' => 'Book',
        ])->id;
    }

    private function openFailure(string $url): int
    {
        $itemId = DB::table('scrape_url_items')->insertGetId([
            'run_id' => $this->runId,
            'shop_id' => $this->shopId,
            'url' => $url,
            'status' => 'failed',
            'created_at' => Date::now('UTC'),
        ], 'id');

        return DB::table('scrape_failures')->insertGetId([
            'scrape_url_item_id' => $itemId,
            'run_id' => $this->runId,
            'shop_id' => $this->shopId,
            'url' => $url,
        ], 'id');
    }

    private function failureState(int $id): mixed
    {
        return DB::table('scrape_failures')->where('id', $id)->value('lifecycle_state');
    }
}
