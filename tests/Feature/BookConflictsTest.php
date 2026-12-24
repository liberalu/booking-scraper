<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\Request\BookQueryInput;
use App\Repositories\BookListReadRepository;
use App\Repositories\BookStatisticsReadRepository;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FixtureDatabase;
use Tests\Support\SyntheticShop;
use Tests\Support\TestDatabase;
use Tests\TestCase;
use Tests\UsesTestDatabase;

/**
 * Two shops spelling one fact differently used to count as a conflict, so the
 * filter was full of "Nieko rimto" against "Nieko rimto, UAB".
 */
final class BookConflictsTest extends TestCase
{
    use UsesTestDatabase;

    private const string TITLE = 'Konfliktų filtro knyga';

    private static ?string $dsn = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::$dsn ??= FixtureDatabase::ensure(
            TestDatabase::dsn(),
            recreate: true,
        );
        $this->useTestDatabase(self::$dsn);
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}>
     */
    public static function pairs(): iterable
    {
        yield 'author word order' => [[
            'author' => 'Murakami, Haruki',
        ], [
            'author' => 'Haruki Murakami',
        ], false];
        yield 'author diacritics' => [[
            'author' => 'Peter Høeg',
        ], [
            'author' => 'Peter Hoeg',
        ], false];
        yield 'author suffix' => [[
            'author' => 'Rolf Michaelis (sud.)',
        ], [
            'author' => 'Rolf Michaelis',
        ], false];
        yield 'another author' => [[
            'author' => 'Haruki Murakami',
        ], [
            'author' => 'Ryū Murakami',
        ], true];
        yield 'publisher case endings' => [[
            'publisher' => 'Baltos lankos',
        ], [
            'publisher' => 'Baltų lankų leidyba',
        ], false];
        yield 'publisher legal form' => [[
            'publisher' => 'Nieko rimto',
        ], [
            'publisher' => 'Nieko rimto, UAB',
        ], false];
        yield 'another publisher' => [[
            'publisher' => 'Baltos lankos',
        ], [
            'publisher' => 'Vilniaus universiteto leidykla',
        ], true];
        yield 'one shop silent' => [[
            'publisher' => 'Vaga',
        ], [
            'publisher' => null,
        ], false];
        yield 'another year' => [[
            'year' => 2024,
        ], [
            'year' => 2026,
        ], true];
    }

    /**
     * @param  array<string, mixed>  $one
     * @param  array<string, mixed>  $two
     */
    #[Group('db')]
    #[DataProvider('pairs')]
    public function testOnlyARealDisagreementIsAConflict(array $one, array $two, bool $conflict): void
    {
        $statistics = new BookStatisticsReadRepository();
        $before = $statistics->stats()['conflicts'];

        $book = DB::table('books')->insertGetId([
            'title' => self::TITLE,
            'data_source' => 'shop_inferred',
        ]);
        foreach ([
            SyntheticShop::SHOP => $one,
            SyntheticShop::SHOP_TWO => $two,
        ] as $shop => $values) {
            DB::table('shop_books')->insert($values + [
                'shop_id' => DB::table('shops')->where('name', $shop)->value('id'),
                'book_id' => $book,
                'url' => "https://{$shop}.example/konfliktu-filtro-knyga",
                'title' => self::TITLE,
                'match_status' => 'matched',
                'is_active' => true,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);
        }

        self::assertSame($conflict ? [$book] : [], $this->listed(true));
        self::assertSame($conflict ? [] : [$book], $this->listed(false));
        self::assertSame($before + (int) $conflict, $statistics->stats()['conflicts']);
    }

    /**
     * @return list<int>
     */
    private function listed(bool $hasConflicts): array
    {
        $page = (new BookListReadRepository())->index(new BookQueryInput(
            page: 1,
            perPage: 10,
            year: null,
            shopCountMin: null,
            shopCountMax: null,
            hasIsbn: null,
            hasShops: null,
            hasConflicts: $hasConflicts,
            dataSource: null,
            search: self::TITLE,
            format: null,
        ));
        foreach ($page->books as $book) {
            self::assertSame($hasConflicts, $book['has_conflicts']);
        }

        return array_column($page->books, 'id');
    }
}
