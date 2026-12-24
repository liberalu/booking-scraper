<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Models\Shop;
use App\Models\ShopBook;
use App\Models\ShopBookAttribute;
use App\Repositories\ShopBookRelationsRepository;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\Support\TestDatabase;

final class ShopBookRelationsRepositoryTest extends TestCase
{
    private int $bookId;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $shopId = Shop::firstOrCreate([
            'name' => 'relations-test',
        ], [
            'base_url' => 'https://relations-test.test',
        ])->id;
        $this->bookId = ShopBook::create([
            'shop_id' => $shopId,
            'url' => 'https://relations-test.test/a',
            'title' => 'Book',
        ])->id;
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('authorStrings')]
    public function testSplitsAnAuthorString(?string $raw, array $expected): void
    {
        self::assertSame($expected, ShopBookRelationsRepository::splitAuthors($raw));
    }

    /**
     * @return iterable<string, array{string|null, list<string>}>
     */
    public static function authorStrings(): iterable
    {
        yield 'null' => [null, []];
        yield 'blank' => ['   ', []];
        yield 'leading separator' => ['; Jonas Biliūnas; Žemaitė', ['Jonas Biliūnas', 'Žemaitė']];
        yield 'empty part between' => ['Jonas Biliūnas;; Žemaitė', ['Jonas Biliūnas', 'Žemaitė']];
        yield 'only a separator' => [' ; ', [';']];
    }

    #[DataProvider('authorNames')]
    public function testNormalisesAnAuthorName(string $name, string $expected): void
    {
        self::assertSame($expected, ShopBookRelationsRepository::normalizeAuthor($name));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function authorNames(): iterable
    {
        yield 'lithuanian capitals' => ['ŽEMAITĖ', 'žemaitė'];
        yield 'outer and inner spaces' => ["  Jonas \t Biliūnas ", 'jonas biliūnas'];
        yield 'outer no-break spaces' => ["\u{A0}Jonas\u{A0}Biliūnas\u{A0}", 'jonas biliūnas'];
    }

    public function testAuthorPositionsFollowTheListedOrder(): void
    {
        $relations = new ShopBookRelationsRepository();

        $relations->syncAuthors($this->bookId, 'Pirmas Autorius; PIRMAS AUTORIUS; Antras Autorius');
        self::assertSame([
            'Pirmas Autorius' => 0,
            'Antras Autorius' => 1,
        ], $this->positions());

        $relations->syncAuthors($this->bookId, 'Antras Autorius; Pirmas Autorius');
        self::assertSame([
            'Antras Autorius' => 0,
            'Pirmas Autorius' => 1,
        ], $this->positions());
    }

    #[DataProvider('attributeValues')]
    public function testAttributeValuesAreStoredAsText(mixed $value, ?string $expected): void
    {

        (new ShopBookRelationsRepository())->syncAttributes($this->bookId, [
            'key' => $value,
        ]);

        self::assertSame(
            [$expected],
            ShopBookAttribute::where('shop_book_id', $this->bookId)->pluck('value')->all(),
        );
    }

    /**
     * @return iterable<string, array{mixed, string|null}>
     */
    public static function attributeValues(): iterable
    {
        yield 'null' => [null, null];
        yield 'text' => ['Minkštas', 'Minkštas'];
        yield 'integer' => [336, '336'];
        yield 'boolean' => [true, 'True'];
        yield 'whole float' => [2.0, '2.0'];
        yield 'list' => [[1, 2], '[1,2]'];
        yield 'object without a text form' => [new stdClass(), null];
    }

    /**
     * @return array<mixed>
     */
    private function positions(): array
    {
        return DB::table('shop_book_authors')
            ->join('shop_authors', 'shop_authors.id', '=', 'shop_book_authors.author_id')
            ->where('shop_book_id', $this->bookId)
            ->orderBy('position')
            ->pluck('position', 'name')
            ->all();
    }
}
