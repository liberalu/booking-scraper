<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Models\BookIsbn;
use App\Models\Shop;
use App\Models\ShopBook;
use App\Models\ShopBookAttribute;
use App\Services\Books\ShopBookUpsertService;
use App\Support\Database;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

#[Group('db')]
final class ShopBookUpsertServiceTest extends TestCase
{
    private static ?Capsule $capsule = null;
    private ShopBookUpsertService $repo;
    private int $shopId;
    private static int $isbnCounter = 0;

    protected function setUp(): void
    {
        self::$capsule ??= Database::boot(
            TestDatabase::dsn(),
        );

        DB::beginTransaction();

        $this->repo = new ShopBookUpsertService();
        $this->shopId = Shop::firstOrCreate(
            [
                'name' => 'testshop',
            ],
            [
                'base_url' => 'https://testshop.test',
            ],
        )->id;
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testCreatesANewRow(): void
    {
        $result = $this->repo->upsert($this->shopId, 'https://testshop.test/a', 'Book A', [
            'author' => 'Jane Doe',
            'isbn' => '9786090901595',
            'price' => '12.34',
            'in_stock' => true,
        ]);

        self::assertTrue($result->created);
        self::assertNull($result->oldPrice);
        self::assertSame([], $result->changes);
        self::assertSame('Book A', $result->shopBook->title);
        self::assertSame('created', $result->shopBook->last_run_action);
        self::assertTrue($result->shopBook->is_active);
    }

    #[DataProvider('laterPrices')]
    public function testTheOriginalPriceGoesOnlyWhenTheShopSaysTheDiscountIsOver(
        string $shop,
        ?string $price,
        ?string $original,
        ?string $expected,
    ): void {
        $shopId = Shop::firstOrCreate(
            [
                'name' => $shop,
            ],
            [
                'base_url' => "https://{$shop}.test",
            ],
        )->id;
        $url = "https://{$shop}.test/discount-ended";
        $this->repo->upsert($shopId, $url, 'Book', [
            'price' => '5.25',
            'price_original' => '9.97',
        ]);

        $this->repo->upsert($shopId, $url, 'Book', [
            'price' => $price,
            'price_original' => $original,
        ]);

        self::assertSame($expected, ShopBook::where('url', $url)->firstOrFail()->price_original);
    }

    public function testAPageThatLeavesThePriceOutKeepsTheDiscount(): void
    {
        $url = 'https://testshop.test/priced-by-listing';
        $this->repo->upsert($this->shopId, $url, 'Book', [
            'price' => '14.39',
            'price_original' => '17.99',
        ]);

        $this->repo->upsert($this->shopId, $url, 'Book', [
            'year' => 2026,
        ]);

        $book = ShopBook::where('url', $url)->firstOrFail();
        self::assertSame(['14.39', '17.99', 2026], [$book->price, $book->price_original, $book->year]);
    }

    /**
     * @return Iterator<string, array{string, string|null, string|null, string|null}>
     */
    public static function laterPrices(): Iterator
    {
        yield 'vaga: discount over' => ['vaga', '9.97', null, null];
        yield 'humanitas: discount over' => ['humanitas', '5.25', null, null];
        yield 'still discounted' => ['vaga', '6.00', '9.97', '9.97'];
        yield 'no price on the page at all' => ['vaga', null, null, '9.97'];
        yield 'product page does not show the original' => ['patogupirkti', '5.25', null, '9.97'];
        yield 'shop without a parser' => ['testshop', '5.25', null, '9.97'];
    }

    public function testNormalizesTheUrlBeforeWriting(): void
    {

        $first = $this->repo->upsert($this->shopId, 'https://testshop.test/b/', 'B');
        $second = $this->repo->upsert(
            $this->shopId,
            'https://testshop.test/b?utm_source=x',
            'B',
        );

        self::assertTrue($first->created);
        self::assertFalse($second->created);
        self::assertSame($first->shopBook->id, $second->shopBook->id);
    }

    public function testTracksChangedFieldsAndReturnsOldPrice(): void
    {
        $this->repo->upsert($this->shopId, 'https://testshop.test/c', 'Old Title', [
            'price' => '10.00',
            'publisher' => 'Old Pub',
        ]);

        $result = $this->repo->upsert($this->shopId, 'https://testshop.test/c', 'New Title', [
            'price' => '11.00',
            'publisher' => 'New Pub',
        ]);

        self::assertFalse($result->created);
        self::assertSame('10.00', $result->oldPrice);
        self::assertSame('updated', $result->shopBook->last_run_action);

        $byField = array_column($result->changes, null, 'field');
        self::assertSame(
            [
                'old' => 'Old Title',
                'new' => 'New Title',
                'field' => 'title',
            ],
            [
                'old' => $byField['title']->old,
                'new' => $byField['title']->new,
                'field' => 'title',
            ],
        );
        self::assertSame('Old Pub', $byField['publisher']->old);
        self::assertSame('New Pub', $byField['publisher']->new);
    }

    #[DataProvider('incomingTitles')]
    public function testATruncatedTitleDoesNotClobberTheFullOne(
        string $stored,
        string $incoming,
        string $expected,
    ): void {
        $this->repo->upsert($this->shopId, 'https://testshop.test/t', $stored);
        $result = $this->repo->upsert($this->shopId, 'https://testshop.test/t', $incoming);

        self::assertSame($expected, $result->shopBook->title);
        self::assertSame($stored !== $expected, in_array('title', array_column($result->changes, 'field'), true));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function incomingTitles(): iterable
    {
        $full = 'Šizofrenijos prodrominio periodo psichopatologija';
        yield 'cut by dots' => [$full, 'Šizofrenijos prodrominio periodo...', $full];
        yield 'cut by ellipsis' => [$full, 'Šizofrenijos prodrominio…', $full];
        yield 'cut after a full stop' => ['Vilnius. Panegirika', 'Vilnius....', 'Vilnius. Panegirika'];
        yield 'full replaces cut' => ['Šizofrenijos prodrominio...', $full, $full];
        yield 'another book' => [$full, 'Kitas pavadinimas...', 'Kitas pavadinimas...'];
        yield 'real trailing dots' => ['Ir tada', 'Ir tada...', 'Ir tada...'];
        yield 'shorter without dots' => [$full, 'Šizofrenijos', 'Šizofrenijos'];
    }

    #[DataProvider('conditionalFields')]
    public function testNullDoesNotClobberAnExistingValue(string $field, mixed $value): void
    {

        $this->repo->upsert($this->shopId, 'https://testshop.test/d', 'D', [
            $field => $value,
        ]);
        $result = $this->repo->upsert($this->shopId, 'https://testshop.test/d', 'D', []);

        self::assertEquals($value, $result->shopBook->getAttribute($field));
        self::assertSame([], $result->changes);
    }

    public static function conditionalFields(): Iterator
    {
        yield ['author', 'Kept Author'];
        yield ['isbn', '9786090901595'];
        yield ['publisher', 'Kept Publisher'];
        yield ['year', 2024];
        yield ['format', 'paperback'];
        yield ['description', 'Kept description'];
    }

    public function testReturningBookClearsTheInactiveStamp(): void
    {
        $created = $this->repo->upsert($this->shopId, 'https://testshop.test/e', 'E');
        ShopBook::whereKey($created->shopBook->id)
            ->update([
                'is_active' => false,
                'inactive_since' => Date::now('UTC'),
            ]);

        $result = $this->repo->upsert($this->shopId, 'https://testshop.test/e', 'E');

        self::assertTrue($result->shopBook->is_active);
        self::assertNull($result->shopBook->inactive_since);
    }

    public function testSkuMatchWinsOverUrlSoASlugRenameUpdatesInPlace(): void
    {
        $created = $this->repo->upsert($this->shopId, 'https://testshop.test/old-slug', 'F', [
            'sku' => 'SKU-1',
        ]);

        $result = $this->repo->upsert($this->shopId, 'https://testshop.test/new-slug', 'F', [
            'sku' => 'SKU-1',
        ]);

        self::assertFalse($result->created, 'a renamed slug must not create a second row');
        self::assertSame($created->shopBook->id, $result->shopBook->id);
        self::assertSame('https://testshop.test/new-slug', $result->shopBook->url);

        $urlChange = array_column($result->changes, null, 'field')['url'];
        self::assertSame('https://testshop.test/old-slug', $urlChange->old);
    }

    public function testStaleSkuSplitIdentityDetachesRatherThanViolatingTheUrlConstraint(): void
    {

        $stale = $this->repo->upsert($this->shopId, 'https://testshop.test/wrong', 'X', [
            'sku' => 'SKU-2',
        ])->shopBook;
        $owner = $this->repo->upsert($this->shopId, 'https://testshop.test/right', 'Y')->shopBook;

        $result = $this->repo->upsert($this->shopId, 'https://testshop.test/right', 'Y', [
            'sku' => 'SKU-2',
        ]);

        self::assertSame($owner->id, $result->shopBook->id);
        self::assertSame('SKU-2', $result->shopBook->sku);
        self::assertNull(ShopBook::findOrFail($stale->id)->sku);
    }

    public function testIsbnDriftUnlinksAStaleCanonicalMatch(): void
    {
        [$ownedIsbn, $otherIsbn] = [$this->uniqueIsbn(), $this->uniqueIsbn()];
        $bookId = DB::table('books')->insertGetId(
            [
                'title' => 'Canonical',
                'data_source' => 'shop_inferred',
            ],
            'id',
        );
        BookIsbn::create([
            'book_id' => $bookId,
            'isbn' => $ownedIsbn,
            'isbn_type' => 'isbn13',
        ]);

        $created = $this->repo->upsert($this->shopId, 'https://testshop.test/g', 'G', [
            'isbn' => $ownedIsbn,
        ])->shopBook;
        ShopBook::whereKey($created->id)->update([
            'book_id' => $bookId,
            'match_status' => 'matched',
        ]);

        $result = $this->repo->upsert($this->shopId, 'https://testshop.test/g', 'G', [
            'isbn' => $otherIsbn,
        ]);

        self::assertNull($result->shopBook->book_id, 'stale link must be cleared');
        self::assertSame('unmatched', $result->shopBook->match_status);

        $fields = array_column($result->changes, 'field');
        self::assertContains('book_id', $fields);
        self::assertContains('match_status', $fields);
    }

    public function testIsbnChangeKeepsTheLinkWhenTheCanonicalOwnsBoth(): void
    {
        [$ownedIsbn, $otherIsbn] = [$this->uniqueIsbn(), $this->uniqueIsbn()];
        $bookId = DB::table('books')->insertGetId(
            [
                'title' => 'Canonical',
                'data_source' => 'shop_inferred',
            ],
            'id',
        );
        foreach ([$ownedIsbn, $otherIsbn] as $isbn) {
            BookIsbn::create([
                'book_id' => $bookId,
                'isbn' => $isbn,
                'isbn_type' => 'isbn13',
            ]);
        }

        $created = $this->repo->upsert($this->shopId, 'https://testshop.test/h', 'H', [
            'isbn' => $ownedIsbn,
        ])->shopBook;
        ShopBook::whereKey($created->id)->update([
            'book_id' => $bookId,
            'match_status' => 'matched',
        ]);

        $result = $this->repo->upsert($this->shopId, 'https://testshop.test/h', 'H', [
            'isbn' => $otherIsbn,
        ]);

        self::assertSame($bookId, $result->shopBook->book_id);
    }

    public function testMultiAuthorStringBecomesOrderedRows(): void
    {
        $book = $this->repo->upsert($this->shopId, 'https://testshop.test/i', 'I', [
            'author' => 'Jolanta Skridailė, Vilija Vyšniauskienė',
        ])->shopBook;

        $rows = DB::table('shop_book_authors')
            ->join('shop_authors', 'shop_authors.id', '=', 'shop_book_authors.author_id')
            ->where('shop_book_id', $book->id)
            ->orderBy('position')
            ->pluck('shop_authors.name')
            ->all();

        self::assertSame(['Jolanta Skridailė', 'Vilija Vyšniauskienė'], $rows);
    }

    public function testRepeatedAuthorNameYieldsOneRow(): void
    {
        $book = $this->repo->upsert($this->shopId, 'https://testshop.test/j', 'J', [
            'author' => 'Same Name and Same Name',
        ])->shopBook;

        self::assertSame(
            1,
            DB::table('shop_book_authors')->where('shop_book_id', $book->id)->count(),
        );
    }

    public function testAuthorListShrinksWhenTheShopDropsOne(): void
    {
        $url = 'https://testshop.test/k';
        $book = $this->repo->upsert($this->shopId, $url, 'K', [
            'author' => 'A Author; B Author',
        ])->shopBook;
        self::assertSame(2, DB::table('shop_book_authors')->where('shop_book_id', $book->id)->count());

        $this->repo->upsert($this->shopId, $url, 'K', [
            'author' => 'B Author',
        ]);

        $remaining = DB::table('shop_book_authors')
            ->join('shop_authors', 'shop_authors.id', '=', 'shop_book_authors.author_id')
            ->where('shop_book_id', $book->id)
            ->pluck('shop_authors.name')
            ->all();
        self::assertSame(['B Author'], $remaining);
    }

    public function testPartialPropertiesDoNotDropEarlierAttributes(): void
    {
        $url = 'https://testshop.test/l';
        $book = $this->repo->upsert($this->shopId, $url, 'L', [], [
            'pages' => 336,
            'cover_type' => 'Minkštas',
        ])->shopBook;

        $this->repo->upsert($this->shopId, $url, 'L', [], [
            'pages' => 340,
        ]);

        $attrs = ShopBookAttribute::where('shop_book_id', $book->id)
            ->pluck('value', 'key')
            ->all();

        self::assertSame('340', $attrs['pages']);
        self::assertSame('Minkštas', $attrs['cover_type'], 'earlier attribute must survive');
    }

    public function testTypeIsInferredWhenNotSupplied(): void
    {
        $result = $this->repo->upsert($this->shopId, 'https://testshop.test/m', 'Some Novel', [
            'author' => 'An Author',
            'isbn' => '9786090901595',
            'format' => 'paperback',
        ]);

        self::assertSame('book', $result->shopBook->type);
    }

    public function testToyTitleWithoutBookSignalsIsNotABook(): void
    {
        $result = $this->repo->upsert($this->shopId, 'https://testshop.test/n', 'Stalo žaidimas Kataną');

        self::assertSame('non_book', $result->shopBook->type);
    }

    private function uniqueIsbn(): string
    {
        $body = '978' . substr(str_pad((string) ((int) getmypid() * 1000 + self::$isbnCounter++), 9, '0', STR_PAD_LEFT), -9);
        $total = 0;
        foreach (str_split($body) as $i => $digit) {
            $total += (int) $digit * ($i % 2 === 0 ? 1 : 3);
        }

        return $body . ((10 - $total % 10) % 10);
    }
}
