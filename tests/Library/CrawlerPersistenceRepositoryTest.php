<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Models\Shop;
use App\Repositories\CrawlerPersistenceRepository;
use App\Repositories\ShopBookRepository;
use App\Repositories\UpsertResult;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class CrawlerPersistenceRepositoryTest extends TestCase
{
    private int $shopId;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $this->shopId = Shop::firstOrCreate([
            'name' => 'persistence-test',
        ], [
            'base_url' => 'https://persistence-test.test',
        ])->id;
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    #[DataProvider('stockValues')]
    public function testThePriceRowRecordsAvailability(mixed $inStock, bool $expected): void
    {
        $result = $this->upsert([]);

        self::assertTrue((new CrawlerPersistenceRepository())->appendPrice($result, [
            'price' => '9.99',
            'in_stock' => $inStock,
        ], null));

        $rows = DB::table('prices')->where('shop_book_id', $result->shopBook->id)->get(['price', 'in_stock'])->all();
        self::assertEquals([(object) [
            'price' => '9.99',
            'in_stock' => $expected,
        ]], $rows);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function stockValues(): iterable
    {
        yield 'in stock' => [true, true];
        yield 'out of stock' => [false, false];
        yield 'unknown counts as in stock' => [null, true];
        yield 'quantity' => [7, true];
    }

    public function testOnlyTrackedFieldsGetAnUpdateTime(): void
    {
        $this->upsert([
            'publisher' => 'Alma littera',
        ]);
        $result = $this->upsert([
            'publisher' => 'Baltos lankos',
        ], 'Renamed');

        (new CrawlerPersistenceRepository())->recordChanges($result, null);

        $bookId = $result->shopBook->id;
        self::assertSame([
            'title' => 'Renamed',
            'publisher' => 'Baltos lankos',
        ], DB::table('shop_book_changes')->where('shop_book_id', $bookId)->orderBy('id')->pluck('new_value', 'field')->all());
        self::assertSame(
            ['publisher'],
            DB::table('shop_book_field_updates')->where('shop_book_id', $bookId)->pluck('field')->all(),
        );
    }

    public function testAnUnchangedBookRecordsNothing(): void
    {
        $result = $this->upsert([]);

        (new CrawlerPersistenceRepository())->recordChanges($result, null);

        self::assertFalse(DB::table('shop_book_changes')->where('shop_book_id', $result->shopBook->id)->exists());
        self::assertFalse(DB::table('shop_book_field_updates')->where('shop_book_id', $result->shopBook->id)->exists());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function upsert(array $data, string $title = 'Original'): UpsertResult
    {
        return (new ShopBookRepository())->upsert($this->shopId, 'https://persistence-test.test/a', $title, $data);
    }
}
