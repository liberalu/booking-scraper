<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Shop;
use App\Models\ShopBook;
use App\Services\Books\ShopBookUpsertService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FixtureDatabase;
use Tests\Support\TestDatabase;
use Tests\TestCase;
use Tests\UsesTestDatabase;

#[Group('db')]
final class HideGoodsTest extends TestCase
{
    use UsesTestDatabase;

    private ShopBook $film;
    private ShopBook $book;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTestDatabase(FixtureDatabase::ensure(
            TestDatabase::dsn(),
            recreate: true,
        ));
        DB::beginTransaction();

        $shopId = Shop::query()->create([
            'name' => 'goods-test',
            'base_url' => 'https://goods.test',
        ])->id;
        $upserts = new ShopBookUpsertService();
        $this->film = $upserts->upsert($shopId, 'https://goods.test/film', 'Broliai (DVD)')->shopBook;
        $this->book = $upserts->upsert($shopId, 'https://goods.test/book', 'Dienoraštis')->shopBook;
        DB::table('discovered_urls')->insert([
            'shop_id' => $shopId,
            'url' => $this->film->url,
            'normalized_url' => $this->film->url,
            'source' => 'category',
            'url_type' => 'product',
            'fail_count' => 0,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
            'shop_book_id' => $this->film->id,
        ]);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function testWithoutApplyItOnlyLists(): void
    {
        $this->pendingCommand('books:hide-goods')
            ->expectsOutputToContain('Broliai (DVD)')
            ->doesntExpectOutputToContain('Dienoraštis')
            ->assertExitCode(0);

        self::assertTrue($this->film->refresh()->is_active);
    }

    public function testApplyDelistsTheGoodsAndNothingElse(): void
    {
        $this->pendingCommand('books:hide-goods --apply')->assertExitCode(0);

        $this->film->refresh();
        self::assertFalse($this->film->is_active);
        self::assertNotNull($this->film->inactive_since);
        self::assertSame('non_book', $this->film->type);
        self::assertSame('non_product', DB::table('discovered_urls')->where('shop_book_id', $this->film->id)->value('url_type'));
        self::assertTrue($this->book->refresh()->is_active);
    }
}
