<?php

declare(strict_types=1);

namespace Tests\Library;

use App\DTO\ReadModel\DailyPrice;
use App\DTO\Request\BookQueryInput;
use App\Models\Book;
use App\Models\Shop;
use App\Models\ShopBook;
use App\Repositories\BookDetailReadRepository;
use App\Repositories\BookListReadRepository;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

#[Group('db')]
final class BookListReadRepositoryTest extends TestCase
{
    private const string PREFIX = 'Sąrašo knyga ';
    private const string ISBN = '9791032305690';

    /**
     * Sold by one shop, by two that agree, by three that do not, and by none.
     */
    private const array LISTED_TITLES = [
        'viena' => ['Knyga'],
        'dvi' => ['Knyga', 'Knyga'],
        'trys' => ['Knyga', 'Knyga', 'Visai kita'],
        'jokios' => [],
    ];

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        foreach (array_keys(self::LISTED_TITLES) as $index => $name) {
            $this->plant($name, 2001 + $index);
        }
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('filters')]
    public function testFiltersNarrowTheList(BookQueryInput $input, array $expected): void
    {
        $page = new BookListReadRepository()->page($input);

        self::assertSame($expected, array_map(
            static fn (Book $book): string => str_replace(self::PREFIX, '', $book->title),
            $page->items,
        ));
        self::assertSame(count($expected), $page->total);
    }

    /**
     * @return iterable<string, array{BookQueryInput, list<string>}>
     */
    public static function filters(): iterable
    {
        yield 'the title alone' => [self::input(), ['jokios', 'trys', 'dvi', 'viena']];
        yield 'part of the title' => [self::input(search: 'KNYGA DVI'), ['dvi']];
        yield 'year' => [self::input(year: 2002), ['dvi']];
        yield 'a known language' => [self::input(hasLanguage: true), ['viena']];
        yield 'no language' => [self::input(hasLanguage: false), ['jokios', 'trys', 'dvi']];
        yield 'shops disagree' => [self::input(hasConflicts: true), ['trys']];
        yield 'shops agree' => [self::input(hasConflicts: false), ['jokios', 'dvi', 'viena']];
        yield 'at least two shops' => [self::input(shopCountMin: 2), ['trys', 'dvi']];
        yield 'at most two shops' => [self::input(shopCountMax: 2), ['dvi', 'viena']];
        yield 'exactly two shops' => [self::input(shopCountMin: 2, shopCountMax: 2), ['dvi']];
        yield 'isbn' => [self::input(search: '979-10-323-0569-0'), ['viena']];
        yield 'an isbn nobody has' => [self::input(search: '9791032305691'), []];
    }

    public function testWithoutASearchEveryBookIsListed(): void
    {
        self::assertSame(Book::query()->count(), new BookListReadRepository()->page(self::input(search: ''))->total);
    }

    public function testTheRowsComeWithTheirIsbnsAuthorsAndPublisher(): void
    {
        $book = new BookListReadRepository()->page(self::input())->items[0];

        self::assertEqualsCanonicalizing(['isbns', 'authors', 'publisher'], array_keys($book->getRelations()));
    }

    public function testDailyPricesAreTheHighestOfEachDayByShopAndDate(): void
    {
        $book = Book::where('title', self::PREFIX . 'dvi')->sole();
        [$first, $second] = $book->shopBooks()->orderBy('id')->get()->all();
        foreach ([
            [$second, '5.00', '2026-03-04 10:00:00'],
            [$first, '9.00', '2026-03-05 10:00:00'],
            [$first, '7.00', '2026-03-04 10:00:00'],
            [$first, '8.00', '2026-03-04 12:00:00'],
            [$first, '1.00', '2026-03-01 10:00:00'],
        ] as [$listing, $price, $at]) {
            DB::table('prices')->insert([
                'shop_book_id' => $listing->id,
                'price' => $price,
                'in_stock' => true,
                'scraped_at' => $at,
            ]);
        }

        self::assertEquals([
            new DailyPrice('list-test-0', '2026-03-04', 8.0),
            new DailyPrice('list-test-0', '2026-03-05', 9.0),
            new DailyPrice('list-test-1', '2026-03-04', 5.0),
        ], new BookDetailReadRepository()->dailyPrices($book, Date::parse('2026-03-02', 'UTC')));
    }

    private static function input(
        string $search = self::PREFIX,
        ?int $year = null,
        ?int $shopCountMin = null,
        ?int $shopCountMax = null,
        ?bool $hasConflicts = null,
        ?bool $hasLanguage = null,
    ): BookQueryInput {
        return new BookQueryInput(
            page: 1,
            perPage: 10,
            year: $year,
            shopCountMin: $shopCountMin,
            shopCountMax: $shopCountMax,
            hasIsbn: null,
            hasShops: null,
            hasConflicts: $hasConflicts,
            dataSource: null,
            search: $search,
            format: null,
            hasLanguage: $hasLanguage,
        );
    }

    private function plant(string $name, int $year): void
    {
        $bookId = DB::table('books')->insertGetId([
            'title' => self::PREFIX . $name,
            'data_source' => 'manual',
            'year' => $year,
            'languages' => $name === 'viena' ? '{lietuvių}' : null,
        ]);
        if ($name === 'viena') {
            DB::table('book_isbns')->insert([
                'book_id' => $bookId,
                'isbn' => self::ISBN,
            ]);
        }
        foreach (self::LISTED_TITLES[$name] ?? [] as $index => $title) {
            ShopBook::forceCreate([
                'shop_id' => Shop::firstOrCreate([
                    'name' => "list-test-{$index}",
                ], [
                    'base_url' => 'https://list-test.test',
                ])->id,
                'url' => "https://list-test.test/{$name}-{$index}",
                'title' => $title,
                'book_id' => $bookId,
            ]);
        }
    }
}
