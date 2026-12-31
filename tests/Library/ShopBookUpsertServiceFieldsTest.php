<?php

declare(strict_types=1);

namespace Tests\Library;

use App\DTO\FieldChange;
use App\DTO\ScrapedBook;
use App\Models\Shop;
use App\Models\ShopBook;
use App\Services\Books\ShopBookUpsertService;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Tests\Support\TestDatabase;

final class ShopBookUpsertServiceFieldsTest extends TestCase
{
    private const string URL = 'https://upsert-test.test/a';

    private int $shopId;
    private ShopBookUpsertService $repo;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $this->shopId = Shop::firstOrCreate([
            'name' => 'upsert-test',
        ], [
            'base_url' => 'https://upsert-test.test',
        ])->id;
        $this->repo = new ShopBookUpsertService();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testAnUpdateIsWrittenToTheDatabase(): void
    {
        $this->upsert([
            'price' => '10.00',
        ]);

        $book = $this->upsert([
            'price' => '11.00',
        ], 'Renamed');

        self::assertSame('Renamed', $book->title);
        self::assertSame('11.00', $book->price);
        self::assertSame('updated', $book->last_run_action);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('availability')]
    public function testAvailabilityIsStoredOnCreateAndOnUpdate(array $data, bool $expected): void
    {
        self::assertSame($expected, $this->upsert($data)->in_stock);

        ShopBook::where('url', self::URL)->update([
            'in_stock' => !$expected,
        ]);
        self::assertSame($expected, $this->upsert($data)->in_stock);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function availability(): iterable
    {
        yield 'not reported' => [[], true];
        yield 'unknown' => [[
            'in_stock' => null,
        ], true];
        yield 'in stock' => [[
            'in_stock' => true,
        ], true];
        yield 'out of stock' => [[
            'in_stock' => false,
        ], false];
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $properties
     */
    #[DataProvider('types')]
    public function testTheTypeOfANewBook(array $data, ?array $properties, string $expected): void
    {
        self::assertSame($expected, $this->upsert($data, 'Altorių šešėly', $properties)->type);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>|null, string}>
     */
    public static function types(): iterable
    {
        yield 'supplied type wins over the format' => [[
            'type' => 'ebook',
            'format' => 'paperback',
        ], null, 'ebook'];
        yield 'audio category' => [[
            'categories' => ['Audioknygos'],
        ], null, 'audio'];
        yield 'author and page count' => [[
            'author' => 'Vincas Mykolaitis-Putinas',
        ], [
            'pages' => 400,
        ], 'book'];
        yield 'author only' => [[
            'author' => 'Vincas Mykolaitis-Putinas',
        ], null, 'non_book'];
    }

    public function testTheTypeIsInferredAgainOnlyWhenAFormatArrives(): void
    {
        $this->upsert([
            'type' => 'book',
        ]);

        self::assertSame('book', $this->upsert([
            'price' => '5.00',
        ])->type);
        self::assertSame('audio', $this->upsert([
            'format' => 'audiobook',
        ])->type);
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $incoming
     */
    #[DataProvider('formatsThatNeedMoreSignals')]
    public function testAnUnfamiliarFormatIsJudgedWithTheStoredMetadata(
        array $stored,
        array $incoming,
        string $expected,
    ): void {
        $this->upsert($stored);

        self::assertSame($expected, $this->upsert($incoming)->type);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, string}>
     */
    public static function formatsThatNeedMoreSignals(): iterable
    {
        yield 'nothing else known' => [[], [
            'format' => 'spiralė',
        ], 'non_book'];
        yield 'stored author' => [[
            'author' => 'Vincas Mykolaitis-Putinas',
        ], [
            'format' => 'spiralė',
        ], 'book'];
        yield 'stored isbn' => [[
            'isbn' => '9780306406157',
        ], [
            'format' => 'spiralė',
        ], 'book'];
        yield 'stored author and year, blank format' => [[
            'author' => 'Vincas Mykolaitis-Putinas',
            'year' => 1933,
        ], [
            'format' => '',
        ], 'book'];
        yield 'stored categories' => [[
            'categories' => ['Audioknygos'],
        ], [
            'format' => 'mp3',
        ], 'audio'];
        yield 'new categories replace the stored ones' => [[
            'categories' => ['Romanai'],
        ], [
            'categories' => ['Audioknygos'],
            'format' => 'mp3',
        ], 'audio'];
    }

    #[DataProvider('prices')]
    public function testOnlyNumericPricesAreStored(mixed $price, ?string $expected): void
    {
        self::assertSame($expected, $this->upsert([
            'price' => $price,
        ])->price);
    }

    /**
     * @return iterable<string, array{mixed, string|null}>
     */
    public static function prices(): iterable
    {
        yield 'null' => [null, null];
        yield 'numeric text' => ['12.34', '12.34'];
        yield 'integer' => [12, '12.00'];
        yield 'float' => [12.5, '12.50'];
        yield 'infinite' => [INF, null];
        yield 'words' => ['kaina tikslinama', null];
    }

    public function testCategoriesKeepOnlyText(): void
    {
        self::assertSame(['Romanai', 'Poezija'], $this->upsert([
            'categories' => ['Romanai', 7, null, 'Poezija'],
        ])->categories);
    }

    public function testATitleOfOnlyDotsIsNotACutTitle(): void
    {
        $this->upsert([], 'Altorių šešėly');

        self::assertSame('...', $this->upsert([], '...')->title);
    }

    public function testAnUnlinkedBookReportsJustTheIsbnThatAppeared(): void
    {
        $this->upsert();

        $result = $this->repo->upsert($this->shopId, self::URL, 'Title', [
            'isbn' => '9780306406157',
        ]);

        self::assertEquals([FieldChange::between('isbn', null, '9780306406157')], $result->changes);
    }

    public function testANewIsbnIsReportedAfterTheOtherChanges(): void
    {
        $this->upsert();

        $result = $this->repo->upsert($this->shopId, self::URL, 'Kitas', [
            'author' => 'Ona Onaitė',
            'isbn' => '9780306406157',
        ]);

        self::assertSame(['title', 'author', 'isbn'], array_column($result->changes, 'field'));
    }

    public function testStoresWhatThePageSaysBesidesTheTrackedFields(): void
    {
        $columns = [
            'image_url' => 'https://fields.test/a.jpg',
            'categories' => ['Romanai'],
            'price' => '9.99',
            'price_original' => '12.99',
            'planned_availability_date' => '2027-01-18',
            'rating' => '4.5',
            'review_count' => 10,
        ];

        self::assertSame($columns, ScrapedBook::from([
            ...$columns,
            'categories' => [7, 'Romanai'],
        ])->untrackedColumns());
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('scrapesWithoutANewIsbn')]
    public function testTheCanonicalLinkSurvivesAScrapeWithoutANewIsbn(array $data): void
    {
        $id = $this->upsert([
            'isbn' => '9780306406157',
        ])->id;
        $bookId = DB::table('books')->insertGetId([
            'title' => 'Canonical',
            'data_source' => 'manual',
        ], 'id');
        ShopBook::whereKey($id)->update([
            'book_id' => $bookId,
            'match_status' => 'matched',
        ]);

        self::assertSame($bookId, $this->upsert($data)->book_id);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function scrapesWithoutANewIsbn(): iterable
    {
        yield 'no isbn' => [[]];
        yield 'same isbn' => [[
            'isbn' => '9780306406157',
        ]];
    }

    public function testASkuMatchAtTheSameUrlIsNotAConflict(): void
    {
        $logger = $this->logger();
        $repo = new ShopBookUpsertService($logger);
        $data = [
            'sku' => 'SKU-9',
        ];
        $repo->upsert($this->shopId, self::URL, 'Title', $data);

        $book = $repo->upsert($this->shopId, self::URL, 'Title', $data)->shopBook->refresh();

        self::assertSame('SKU-9', $book->sku);
        self::assertSame([], $logger->lines);
    }

    public function testDetachingAStaleSkuIsLogged(): void
    {
        $logger = $this->logger();
        $repo = new ShopBookUpsertService($logger);
        $data = [
            'sku' => 'SKU-9',
        ];
        $stale = $repo->upsert($this->shopId, 'https://upsert-test.test/wrong', 'Title', $data)->shopBook->id;
        $owner = $repo->upsert($this->shopId, self::URL, 'Title')->shopBook->id;

        $repo->upsert($this->shopId, self::URL, 'Title', $data);

        self::assertSame(
            ["warning: upsert_shop_book: stale SKU SKU-9 detached from shop_book {$stale} "
                . '(url=https://upsert-test.test/wrong) — URL https://upsert-test.test/a already owned by '
                . "shop_book {$owner}. Likely cause: shop reassigned slug after wrong slug was scraped."],
            $logger->lines,
        );
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $properties
     */
    private function upsert(array $data = [], string $title = 'Title', ?array $properties = null): ShopBook
    {
        return $this->repo->upsert($this->shopId, self::URL, $title, $data, $properties)->shopBook->refresh();
    }

    /**
     * @return AbstractLogger&object{lines: list<string>}
     */
    private function logger(): AbstractLogger
    {
        return new class() extends AbstractLogger {
            /**
             * @var list<string>
             */
            public array $lines = [];

            /**
             * @param array<mixed> $context
             */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $replacements = [];
                foreach ($context as $key => $value) {
                    $replacements["{{$key}}"] = is_scalar($value) ? (string) $value : '';
                }
                $this->lines[] = (is_string($level) ? $level : '') . ': ' . strtr((string) $message, $replacements);
            }
        };
    }
}
