<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Models\Shop;
use App\Models\ShopBook;
use App\Repositories\MatchingRepository;
use App\Repositories\ShopBookRelationsRepository;
use App\Services\MatchService;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class MatchServiceTest extends TestCase
{
    private const string SHOP = 'matching-test';

    private MatchService $matching;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        $this->matching = new MatchService(new MatchingRepository());
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testLinksWithoutSynthesisingWhenToldNotTo(): void
    {
        $bookId = $this->canonical('9780306406157');
        $known = $this->shopBook('9780306406157');
        $unknown = $this->shopBook('9780804429573');

        self::assertSame([
            'books_linked' => 1,
            'authors_linked' => 0,
            'books_synthesized' => 0,
        ], $this->matching->run(self::SHOP, false)->toArray());
        self::assertSame($bookId, $known->refresh()->book_id);
        self::assertNull($unknown->refresh()->book_id);
    }

    public function testSynthesisAddsTheMissingCanonicalsToTheLinkedOnes(): void
    {
        $this->canonical('9780306406157');
        $this->shopBook('9780306406157');
        $thirteen = $this->shopBook('9780804429573', [
            'title' => 'Trylika skaitmenų',
        ]);
        $ten = $this->shopBook('0198526636', [
            'title' => 'Dešimt skaitmenų',
        ]);

        $result = $this->matching->run(self::SHOP, true);

        self::assertSame(3, $result->booksLinked);
        self::assertGreaterThanOrEqual(2, $result->booksSynthesized);
        self::assertEquals([
            'title' => 'Trylika skaitmenų',
            'data_source' => 'shop_inferred',
            'upcoming_release' => false,
            'publisher' => null,
            'isbn' => '9780804429573',
            'isbn_type' => 'isbn13',
        ], $this->linkedCanonical($thirteen));
        self::assertEquals([
            'title' => 'Dešimt skaitmenų',
            'data_source' => 'shop_inferred',
            'upcoming_release' => false,
            'publisher' => null,
            'isbn' => '0198526636',
            'isbn_type' => 'isbn10',
        ], $this->linkedCanonical($ten));
    }

    #[DataProvider('knownPublishers')]
    public function testSynthesisTakesTheTitleFromTheMostTrustedShopAndTheEarliestPublisher(bool $publisherExists): void
    {
        if ($publisherExists) {
            DB::table('publishers')->insert([
                'name' => 'Pirmoji leidykla',
            ]);
        }
        $isbn = '9780804429573';
        $this->shopBook($isbn, [
            'title' => 'Be leidyklos',
            'first_seen_at' => '2026-01-01 00:00:00',
        ]);
        $this->shopBook($isbn, [
            'title' => 'Iš Humanitas',
            'publisher' => 'Vėlesnė leidykla',
            'first_seen_at' => '2026-03-01 00:00:00',
        ], 'humanitas');
        $vaga = $this->shopBook($isbn, [
            'title' => 'Iš Vagos',
            'publisher' => 'Pirmoji leidykla',
            'first_seen_at' => '2026-02-01 00:00:00',
        ], 'vaga');
        $this->shopBook($isbn, [
            'title' => 'Iš Pegaso',
            'publisher' => 'Vėliausia leidykla',
            'first_seen_at' => '2026-04-01 00:00:00',
        ], 'pegasas');

        $this->matching->run('vaga', true);

        self::assertEquals([
            'title' => 'Iš Vagos',
            'data_source' => 'shop_inferred',
            'upcoming_release' => false,
            'publisher' => 'Pirmoji leidykla',
            'isbn' => $isbn,
            'isbn_type' => 'isbn13',
        ], $this->linkedCanonical($vaga));
    }

    public function testTheOldestListingWinsBetweenEquallyTrustedOnes(): void
    {
        $isbn = '9780804429573';
        $first = $this->shopBook($isbn, [
            'title' => 'Senesnis',
        ]);
        $this->shopBook($isbn, [
            'title' => 'Naujesnis',
            'url' => 'https://matching-test.test/kitas',
        ]);
        $first->update([
            'price' => '5.00',
        ]);

        $this->matching->run(self::SHOP, true);

        self::assertSame('Senesnis', $this->linkedCanonical($first)['title']);
    }

    /**
     * @param list<string> $known    canonical authors as the library writes them
     * @param list<string> $shop     as the listing names them
     * @param list<string> $expected
     */
    #[DataProvider('shopAuthors')]
    public function testASynthesisedBookTakesTheAuthorsOfItsListing(array $known, array $shop, array $expected): void
    {
        foreach ($known as $name) {
            DB::table('authors')->insert([
                'name' => $name,
                'normalized_name' => str_replace(',', '', mb_strtolower($name)),
            ]);
        }
        $listing = $this->shopBook('9780804429573');
        new ShopBookRelationsRepository()->syncAuthors($listing->id, $shop);

        $this->matching->run(self::SHOP, true);

        self::assertSame($expected, $this->credited($listing));
        self::assertSame(0, $this->matching->creditShopAuthors());
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, list<string>}>
     */
    public static function shopAuthors(): iterable
    {
        yield 'known to the library' => [['Bandytojas, Zigfridas'], ['Zigfridas Bandytojas'], ['Bandytojas, Zigfridas']];
        yield 'surname first in the shop' => [['Bandytojas, Zigfridas'], ['Bandytojas Zigfridas'], ['Bandytojas, Zigfridas']];
        yield 'two given names' => [['Bandytojas, Zigfridas Jonas'], ['Zigfridas Jonas Bandytojas'], ['Bandytojas, Zigfridas Jonas']];
        yield 'with the years' => [['Bandytojas, Zigfridas (1883–1956)'], ['Zigfridas Bandytojas'], ['Bandytojas, Zigfridas (1883–1956)']];
        yield 'two people of one name' => [
            ['Bandytojas, Zigfridas (1883–1956)', 'Bandytojas, Zigfridas (1990–)'],
            ['Zigfridas Bandytojas'],
            ['Zigfridas Bandytojas'],
        ];
        yield 'unknown, in order' => [[], ['Zigfridas Bandytojas', 'Adelė Bandytoja'], ['Zigfridas Bandytojas', 'Adelė Bandytoja']];
        yield 'the same person twice' => [[], ['Zigfridas Bandytojas', 'Bandytojas,Zigfridas'], ['Zigfridas Bandytojas']];
        yield 'no person' => [[], ['Paperblanks'], []];
    }

    public function testTheFirstListingThatNamesAPersonGivesTheAuthors(): void
    {
        $relations = new ShopBookRelationsRepository();
        $listing = $this->shopBook('9780804429573');
        $relations->syncAuthors($listing->id, ['Paperblanks']);
        foreach (['Zigfridas Bandytojas', 'Adelė Bandytoja'] as $author) {
            $relations->syncAuthors($this->shopBook('9780804429573', [
                'url' => "https://matching-test.test/{$author}",
            ])->id, [$author]);
        }

        $relations->syncAuthors($this->shopBook('9780306406157')->id, ['Adelė Bandytoja']);
        $this->matching->synthesise();
        $this->matching->isbnMatch(self::SHOP);

        self::assertSame(2, $this->matching->creditShopAuthors());
        self::assertSame(['Zigfridas Bandytojas'], $this->credited($listing));
    }

    public function testABookThatIsNotMadeFromShopDataKeepsItsAuthors(): void
    {
        $this->canonical('9780306406157');
        $listing = $this->shopBook('9780306406157');
        new ShopBookRelationsRepository()->syncAuthors($listing->id, ['Zigfridas Bandytojas']);

        $this->matching->run(self::SHOP, true);

        self::assertSame([], $this->credited($listing));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function knownPublishers(): iterable
    {
        yield 'new publisher' => [false];
        yield 'known publisher' => [true];
    }

    private function canonical(string $isbn): int
    {
        $bookId = DB::table('books')->insertGetId([
            'title' => 'Canonical',
            'data_source' => 'manual',
        ], 'id');
        DB::table('book_isbns')->insert([
            'book_id' => $bookId,
            'isbn' => $isbn,
            'isbn_type' => 'isbn13',
        ]);

        return $bookId;
    }

    /**
     * @return array<mixed>
     */
    private function credited(ShopBook $listing): array
    {
        return DB::table('book_authors')
            ->join('authors', 'authors.id', '=', 'book_authors.author_id')
            ->where('book_id', $listing->refresh()->book_id)
            ->where('role', 'author')
            ->orderBy('position')
            ->pluck('name')
            ->all();
    }

    /**
     * @param array<string, string> $attributes
     */
    private function shopBook(string $isbn, array $attributes = [], string $shop = self::SHOP): ShopBook
    {
        $shopId = Shop::firstOrCreate([
            'name' => $shop,
        ], [
            'base_url' => "https://{$shop}.test",
        ])->id;

        return ShopBook::create($attributes + [
            'shop_id' => $shopId,
            'url' => "https://{$shop}.test/{$isbn}",
            'title' => 'Book',
            'isbn' => $isbn,
        ]);
    }

    /**
     * @return array<mixed>
     */
    private function linkedCanonical(ShopBook $shopBook): array
    {
        return (array) DB::table('books')
            ->join('book_isbns', 'book_isbns.book_id', '=', 'books.id')
            ->leftJoin('publishers', 'publishers.id', '=', 'books.publisher_id')
            ->where('books.id', $shopBook->refresh()->book_id)
            ->first([
                'books.title', 'books.data_source', 'books.upcoming_release',
                'publishers.name as publisher', 'book_isbns.isbn', 'book_isbns.isbn_type',
            ]);
    }
}
