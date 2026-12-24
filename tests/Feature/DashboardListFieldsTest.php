<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FixtureDatabase;
use Tests\Support\TestDatabase;
use Tests\TestCase;
use Tests\UsesTestDatabase;

final class DashboardListFieldsTest extends TestCase
{
    use UsesTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dashboard.authentication_disabled' => true,
        ]);
        $this->useTestDatabase(FixtureDatabase::ensure(
            TestDatabase::dsn(),
        ));
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    #[Group('db')]
    public function testAPriceChangeNamesTheShopItHappenedIn(): void
    {
        $id = DB::table('shop_books')
            ->join('shops', 'shops.id', '=', 'shop_books.shop_id')
            ->where('shops.name', 'synthetic-two')
            ->value('shop_books.id');
        DB::table('prices')->delete();
        DB::table('prices')->insert([
            [
                'shop_book_id' => $id,
                'price' => 10,
                'in_stock' => true,
                'scraped_at' => now()->subDays(2),
            ],
            [
                'shop_book_id' => $id,
                'price' => 8,
                'in_stock' => true,
                'scraped_at' => now()->subDay(),
            ],
        ]);

        $this->getJson('/api/prices')
            ->assertOk()
            ->assertJsonCount(1, 'changes')
            ->assertJsonPath('changes.0.shop', 'synthetic-two');
    }

    #[Group('db')]
    public function testAnIssueClusterCarriesTheSeverityOfItsType(): void
    {
        DB::table('validation_issues')
            ->whereNotIn('issue', ['price_zero', 'format_is_dimensions', 'isbn_duplicate'])
            ->delete();

        $clusters = $this->getJson('/api/overview')->assertOk()->json('issue_clusters');
        self::assertIsArray($clusters);

        self::assertEquals([
            'price_zero' => 'critical',
            'format_is_dimensions' => 'info',
            'isbn_duplicate' => 'warning',
        ], array_column($clusters, 'severity', 'issue_type'));
    }
}
