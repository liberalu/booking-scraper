<?php

declare(strict_types=1);

namespace Tests\Library;

use App\DTO\ValidationFinding;
use App\Repositories\ValidationIssueRepository;
use App\Repositories\ValidationRepository;
use App\Services\ValidateService;
use App\Services\ValidationChecks;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class ValidateServiceFindingsTest extends TestCase
{
    private const string BASE = 'https://findings.test';

    private int $shopId;
    private int $runId;
    private ValidationChecks $checks;
    private ValidateService $service;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $database = Database::manager();
        $books = new ValidationRepository(new ValidationIssueRepository($database), $database);
        $this->checks = new ValidationChecks($books);
        $this->service = new ValidateService($books, $this->checks);
        $this->shopId = DB::table('shops')->insertGetId([
            'name' => 'validate-service-findings-test',
            'base_url' => self::BASE,
        ], 'id');
        $this->runId = $this->makeRun();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testRunCountsFindingsPerIssueInAlphabeticalOrder(): void
    {
        $this->makeBook('knyga-pirma', [
            'year' => 1200,
        ]);
        $this->makeBook('kitas-adresas', [
            'price' => null,
        ]);
        $this->makeBook('knyga-antra', [
            'price' => null,
        ]);

        self::assertSame(
            [
                'active_no_price' => 2,
                'in_stock_no_price' => 2,
                'slug_title_mismatch' => 1,
                'year_out_of_range' => 1,
            ],
            $this->service->run($this->shopId, $this->runId),
        );
    }

    public function testAFixedBookHasItsFindingResolvedByTheNextRun(): void
    {
        $bookId = $this->makeBook('knyga', [
            'year' => 1200,
        ]);
        $service = $this->service;
        $service->run($this->shopId, $this->runId);
        DB::table('shop_books')->where('id', $bookId)->update([
            'year' => 2020,
        ]);

        self::assertSame([], $service->run($this->shopId, $this->makeRun()));
        self::assertSame(
            ['resolved'],
            DB::table('validation_issues')->where('shop_book_id', $bookId)->pluck('lifecycle_state')->all(),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, list<string>}>
     */
    public static function singleBooks(): iterable
    {
        yield 'nothing wrong' => [[], true, []];
        yield 'no price in stock' => [[
            'price' => null,
        ], true, ['active_no_price', 'in_stock_no_price']];
        yield 'no price out of stock' => [[
            'price' => null,
            'in_stock' => false,
        ], true, []];
        yield 'no price history in stock' => [[], false, ['no_price_history']];
        yield 'no price history out of stock' => [[
            'in_stock' => false,
        ], false, []];
        yield 'only an isbn' => [[
            'isbn' => '9786090901595',
            'author' => null,
            'year' => null,
        ], true, ['unmatched_has_isbn']];
        yield 'zero price in stock' => [[
            'price' => 0,
        ], true, ['price_zero']];
        yield 'free audiobook' => [[
            'price' => 0,
            'type' => 'audio',
        ], true, []];
        yield 'zero price out of stock' => [[
            'price' => 0,
            'in_stock' => false,
        ], true, []];
        yield 'bad year out of stock' => [[
            'year' => 1200,
            'in_stock' => false,
        ], true, ['year_out_of_range']];
    }

    /**
     * @param array<string, mixed> $columns
     * @param list<string> $expected
     */
    #[DataProvider('singleBooks')]
    public function testPriceChecksIgnoreBooksOutOfStock(array $columns, bool $priceHistory, array $expected): void
    {
        $this->makeBook('knyga', $columns, $priceHistory);

        self::assertSame(
            $expected,
            array_keys($this->service->run($this->shopId, $this->runId)),
        );
    }

    /**
     * @return iterable<string, array{int, list<string>}>
     */
    public static function ages(): iterable
    {
        yield 'within two scan cadences' => [27, []];
        yield 'past two scan cadences' => [29, ['stale_active']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('ages')]
    public function testABookIsStaleAfterTwentyEightDaysUnseen(int $days, array $expected): void
    {
        $this->makeBook('knyga', [
            'last_seen_at' => Date::now('UTC')->subDays($days),
        ]);

        self::assertSame($expected, array_column($this->rows($this->checks->staleness($this->shopId)), 'issue'));
    }

    public function testANonBookProductDoesNotHideTheBooksAroundIt(): void
    {
        $bare = [
            'author' => null,
            'isbn' => null,
            'year' => null,
        ];
        $first = $this->makeBook('knyga-pirma', $bare);
        $this->makeBook('knyga-dvd', [
            ...$bare,
            'title' => 'Knyga (DVD)',
        ]);
        $last = $this->makeBook('knyga-antra', $bare);

        self::assertEqualsCanonicalizing([
            $this->finding('knyga-pirma', $first, 'metadata', 'book_no_metadata', null),
            $this->finding('knyga-antra', $last, 'metadata', 'book_no_metadata', null),
            $this->finding('knyga-pirma', $first, 'type', 'book_no_signals', null),
            $this->finding('knyga-antra', $last, 'type', 'book_no_signals', null),
        ], $this->rows($this->checks->completeness($this->shopId)));
    }

    public function testALegitimateNonBookDoesNotHideTheMisclassifiedOnesAroundIt(): void
    {
        $first = $this->makeBook('knyga-pirma', [
            'type' => 'non_book',
            'isbn' => '9786090901595',
        ]);
        $this->makeBook('knyga-zaidimas', [
            'type' => 'non_book',
            'isbn' => '9786090901601',
            'categories' => '{Žaidimai}',
        ]);
        $last = $this->makeBook('knyga-antra', [
            'type' => 'non_book',
            'isbn' => '9786090901618',
        ]);

        self::assertEqualsCanonicalizing([
            $this->finding('knyga-pirma', $first, 'type', 'non_book_has_isbn', '9786090901595'),
            $this->finding('knyga-antra', $last, 'type', 'non_book_has_isbn', '9786090901618'),
        ], $this->rows($this->checks->classification($this->shopId)));
    }

    /**
     * @return iterable<string, array{string|null, string|null, list<string>}>
     */
    public static function linkedIsbns(): iterable
    {
        yield 'same isbn' => ['9786090901595', '9786090901595', []];
        yield 'isbn13 of the canonical isbn10' => ['9786090901595', '6090901591', []];
        yield 'isbn10 of the canonical isbn13' => ['6090901591', '9786090901595', []];
        yield 'another book' => ['9786090901595', '9785415025626', ['9786090901595 vs 9785415025626']];
        yield 'a book without an isbn' => ['9786090901595', null, ['9786090901595 vs ']];
        yield 'a listing without an isbn' => [null, '9786090901595', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('linkedIsbns')]
    public function testAMatchDriftsOnlyWhenTheIsbnsNameDifferentBooks(
        ?string $shopIsbn,
        ?string $canonicalIsbn,
        array $expected,
    ): void {
        $canonicalId = DB::table('books')->insertGetId([
            'data_source' => 'manual',
            'title' => 'Knyga',
        ], 'id');
        if ($canonicalIsbn !== null) {
            DB::table('book_isbns')->where('isbn', $canonicalIsbn)->delete();
            DB::table('book_isbns')->insert([
                'book_id' => $canonicalId,
                'isbn' => $canonicalIsbn,
            ]);
        }
        $this->makeBook('knyga', [
            'isbn' => $shopIsbn,
            'match_status' => 'matched',
            'book_id' => $canonicalId,
        ]);

        self::assertSame(
            $expected,
            array_column($this->rows($this->checks->matching($this->shopId)), 'raw_value'),
        );
    }

    public function testEachBookGetsOneFindingWithItsAliasCount(): void
    {
        $twice = $this->makeBook('knyga-pirma');
        $this->makeDiscoveredUrl('sena-pirma', $twice);
        $this->makeDiscoveredUrl('dar-senesne-pirma', $twice);
        $once = $this->makeBook('knyga-antra');
        $this->makeDiscoveredUrl('sena-antra', $once);
        $this->makeBook('knyga-trecia');

        self::assertEqualsCanonicalizing([
            $this->finding('knyga-pirma', $twice, 'url', 'url_aliases', '2'),
            $this->finding('knyga-antra', $once, 'url', 'url_aliases', '1'),
        ], $this->rows($this->checks->aliases($this->shopId)));
    }

    #[DataProvider('repeatedBadUrls')]
    public function testABookWithSeveralBadUrlsGetsOneFinding(string $urlType, string $issue): void
    {
        $bookId = $this->makeBook('knyga');
        $this->makeDiscoveredUrl('knyga-sena', $bookId, $urlType);
        $this->makeDiscoveredUrl('knyga-senesne', $bookId, $urlType);

        $counts = $this->service->run($this->shopId, $this->runId);

        self::assertSame(1, $counts[$issue] ?? 0);
        self::assertSame(1, DB::table('validation_issues')->where('shop_book_id', $bookId)->where('issue', $issue)->count());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function repeatedBadUrls(): iterable
    {
        yield 'unreachable' => ['unreachable', 'unreachable_active'];
        yield 'not a product' => ['non_product', 'non_product_active'];
    }

    public function testAnAliasIsFoundWhenBothUrlsEndInTheSameQuery(): void
    {
        $bookId = $this->makeBook('knyga-nauja?iš=/sarasas');
        $this->makeDiscoveredUrl('knyga-sena?iš=/sarasas', $bookId);

        self::assertSame([
            $this->finding('knyga-nauja?iš=/sarasas', $bookId, 'url', 'url_aliases', '1'),
        ], $this->rows($this->checks->aliases($this->shopId)));
    }

    public function testAPlatformRenameThatKeepsTheProductIdIsNotAnAlias(): void
    {
        $bookId = $this->makeBook('zvaigzdes-mirtis-22040177');
        $this->makeDiscoveredUrl('zvaigzdes-kova-22040177', $bookId);

        self::assertSame([], $this->rows($this->checks->aliases($this->shopId)));
    }

    public function testEveryBookWithABrokenSlugIsAcknowledgedUpFront(): void
    {
        $first = $this->makeBook('kale-du-pasaka', [
            'title' => 'Kalėdų pasaka',
        ]);
        $second = $this->makeBook('kale-du-naktis', [
            'title' => 'Kalėdų naktis',
        ]);

        self::assertEqualsCanonicalizing([
            [
                ...$this->finding('kale-du-pasaka', $first, 'slug', 'slug_diacritic_loss', 'kale-du-pasaka'),
                'initial_state' => 'acknowledged',
            ],
            [
                ...$this->finding('kale-du-naktis', $second, 'slug', 'slug_diacritic_loss', 'kale-du-naktis'),
                'initial_state' => 'acknowledged',
            ],
        ], $this->rows($this->checks->slugs($this->shopId)));
    }

    /**
     * @return array{shop_book_id: int, url: string, field: string, issue: string, raw_value: string|null, initial_state: string}
     */
    private function finding(string $slug, int $bookId, string $field, string $issue, ?string $rawValue): array
    {
        return [
            'shop_book_id' => $bookId,
            'url' => self::BASE . "/{$slug}",
            'field' => $field,
            'issue' => $issue,
            'raw_value' => $rawValue,
            'initial_state' => 'new',
        ];
    }

    /**
     * @param  iterable<ValidationFinding>  $findings
     * @return list<array{shop_book_id: int, url: string, field: string, issue: string, raw_value: string|null, initial_state: string}>
     */
    private function rows(iterable $findings): array
    {
        $rows = [];
        foreach ($findings as $finding) {
            $rows[] = $finding->toArray();
        }

        return $rows;
    }

    private function makeRun(): int
    {
        return DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'validate',
            'status' => 'running',
            'started_at' => Date::now('UTC'),
            'urls_processed' => 0,
        ], 'id');
    }

    /**
     * A book no check complains about, unless $columns or $priceHistory say otherwise.
     *
     * @param array<string, mixed> $columns
     */
    private function makeBook(string $slug, array $columns = [], bool $priceHistory = true): int
    {
        $bookId = DB::table('shop_books')->insertGetId([
            'shop_id' => $this->shopId,
            'url' => self::BASE . "/{$slug}",
            'title' => 'Knyga',
            'author' => "Autorius {$slug}",
            'year' => 2020,
            'price' => 10,
            'in_stock' => true,
            'is_active' => true,
            'match_status' => 'unmatched',
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
            ...$columns,
        ], 'id');
        $this->makeDiscoveredUrl($slug, $bookId);
        if ($priceHistory) {
            DB::table('prices')->insert([
                'shop_book_id' => $bookId,
                'price' => 10,
                'in_stock' => true,
                'scraped_at' => Date::now('UTC'),
            ]);
        }

        return $bookId;
    }

    private function makeDiscoveredUrl(string $slug, int $bookId, string $urlType = 'product'): void
    {
        DB::table('discovered_urls')->insert([
            'shop_id' => $this->shopId,
            'url' => self::BASE . "/{$slug}",
            'normalized_url' => self::BASE . "/{$slug}",
            'source' => 'sitemap',
            'url_type' => $urlType,
            'fail_count' => 0,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
            'shop_book_id' => $bookId,
        ]);
    }
}
