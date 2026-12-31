<?php

declare(strict_types=1);

namespace Tests\Library;

use App\DTO\Request\BookQueryInput;
use App\Enums\ShopBookCondition;
use App\Models\Book;
use App\Models\BookIsbn;
use App\Models\Shop;
use App\Models\ShopBook;
use App\Parsers\Patogupirkti\Parser;
use App\Repositories\BookDetailReadRepository;
use App\Repositories\BookListReadRepository;
use App\Repositories\MatchingRepository;
use App\Repositories\ValidationIssueRepository;
use App\Repositories\ValidationRepository;
use App\Services\Books\ShopBookUpsertService;
use App\Services\MatchService;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class ShopBookConditionTest extends TestCase
{
    private const string ISBN = '9786098222197';

    private int $shopId;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $this->shopId = Shop::firstOrCreate([
            'name' => 'condition-test',
        ], [
            'base_url' => 'https://condition.test',
        ])->id;
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    #[DataProvider('titles')]
    public function testTheTitleTellsTheCondition(string $title, ShopBookCondition $condition, string $bookTitle): void
    {
        self::assertSame($condition, ShopBookCondition::fromTitle($title));
        self::assertSame($bookTitle, ShopBookCondition::bookTitle($title));
    }

    public static function titles(): Iterator
    {
        yield ['Kudos', ShopBookCondition::New, 'Kudos'];
        yield ['Kudos (KNYGA SU AUTOGRAFU)', ShopBookCondition::New, 'Kudos (KNYGA SU AUTOGRAFU)'];
        yield ['Kudos (KNYGA SU DEFEKTAIS)', ShopBookCondition::Used, 'Kudos'];
        yield ['Kudos (knyga su defektais))', ShopBookCondition::Used, 'Kudos'];
        yield ['Man skauda (KNYG A SU DEFEKTAIS)', ShopBookCondition::Used, 'Man skauda'];
        yield ['Kudos (knyga su defektais', ShopBookCondition::Used, 'Kudos'];
        yield ['Aš (nedideli viršelio defektai)', ShopBookCondition::Used, 'Aš'];
        yield ['(su defektais) Kudos', ShopBookCondition::Used, 'Kudos'];
        yield ['Produkto defektai', ShopBookCondition::New, 'Produkto defektai'];
        yield ['(su defektu)', ShopBookCondition::Used, '(su defektu)'];
    }

    public function testADamagedCopysCodeHoldsTheIsbn(): void
    {
        $page = '<h1>Dienoraštis (knyga su defektais)</h1><span itemprop="isbn">9786098222197-BR</span>';

        self::assertSame(self::ISBN, Parser::parseProductPage($page)->fields['isbn']);
    }

    #[Group('db')]
    public function testADamagedCopyIsLinkedButDoesNotSetThePrice(): void
    {
        $damaged = $this->listing('Dienoraštis (knyga su defektais)', '3.00');
        $new = $this->listing('Dienoraštis', '12.00');
        self::assertSame('used', $damaged->refresh()->condition);
        self::assertSame('new', $new->refresh()->condition);

        $matcher = new MatchService(new MatchingRepository());
        $matcher->synthesise();
        $matcher->isbnMatch('condition-test');

        $book = Book::query()->findOrFail(BookIsbn::where('isbn', self::ISBN)->sole()->book_id);
        self::assertSame('Dienoraštis', $book->title);
        self::assertSame(2, $book->shopBooks()->count());

        $listed = new BookListReadRepository()->page(new BookQueryInput(
            page: 1,
            perPage: 10,
            year: null,
            shopCountMin: null,
            shopCountMax: null,
            hasIsbn: null,
            hasShops: null,
            hasConflicts: null,
            dataSource: null,
            search: self::ISBN,
            format: null,
        ))->items[0];
        self::assertSame('12.00', $listed->getAttribute('new_copies_min_price'));
        self::assertSame('12.00', $listed->getAttribute('new_copies_max_price'));

        DB::table('prices')->insert([
            'shop_book_id' => $damaged->id,
            'price' => $damaged->price,
            'in_stock' => true,
            'scraped_at' => Date::now('UTC'),
        ]);
        self::assertSame([], new BookDetailReadRepository()->dailyPrices($book, Date::now('UTC')->subDay()));
    }

    #[Group('db')]
    public function testACanonicalMadeFromADamagedCopyIsNamedAfterTheBook(): void
    {
        $this->listing('Dienoraštis (knyga su defektais)', '3.00');

        new MatchService(new MatchingRepository())->synthesise();

        self::assertSame('Dienoraštis', Book::query()->findOrFail(BookIsbn::where('isbn', self::ISBN)->sole()->book_id)->title);
    }

    #[Group('db')]
    public function testADamagedCopyIsNotADuplicateOfTheNewOne(): void
    {
        $this->listing('Dienoraštis (knyga su defektais)', '3.00');
        $this->listing('Dienoraštis', '12.00');
        self::assertCount(0, $this->validation()->sharingAnIsbn($this->shopId));

        $this->listing('Dienoraštis II', '12.00');
        self::assertCount(2, $this->validation()->sharingAnIsbn($this->shopId));
    }

    #[Group('db')]
    public function testDamagedCopiesAreNotDuplicatesOfEachOther(): void
    {
        $this->listing('Dienoraštis (knyga su defektais)', '3.00', 'pirma');
        $this->listing('Dienoraštis (knyga su defektais)', '7.00', 'antra');

        self::assertCount(0, $this->validation()->sharingAnIsbn($this->shopId));
        self::assertCount(0, $this->validation()->sharingTitleAndAuthor($this->shopId));
    }

    #[Group('db')]
    public function testASignedCopyIsNotADuplicateOfTheRegularOne(): void
    {
        $this->listing('Dienoraštis (KNYGA SU AUTOGRAFU)', '12.00');
        $this->listing('Dienoraštis', '12.00');
        self::assertCount(0, $this->validation()->sharingAnIsbn($this->shopId));

        $this->listing('Dienoraštis II (knyga su autografu)', '12.00');
        self::assertCount(2, $this->validation()->sharingAnIsbn($this->shopId));
    }

    private function listing(string $title, string $price, string $slug = ''): ShopBook
    {
        return new ShopBookUpsertService()->upsert($this->shopId, 'https://condition.test/' . md5($title) . $slug, $title, [
            'author' => 'Ona Onaitė',
            'isbn' => self::ISBN,
            'price' => $price,
            'in_stock' => true,
            'type' => 'book',
        ])->shopBook;
    }

    private function validation(): ValidationRepository
    {
        $database = Database::manager();

        return new ValidationRepository(new ValidationIssueRepository($database), $database);
    }
}
