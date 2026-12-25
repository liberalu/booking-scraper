<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Models\Shop;
use App\Models\ShopBook;
use App\Repositories\MatchingRepository;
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
