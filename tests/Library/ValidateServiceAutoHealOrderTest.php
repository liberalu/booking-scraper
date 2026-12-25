<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Models\Shop;
use App\Repositories\ValidationIssueRepository;
use App\Repositories\ValidationRepository;
use App\Services\ValidateService;
use App\Services\ValidationChecks;
use App\Support\Database;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class ValidateServiceAutoHealOrderTest extends TestCase
{
    private static ?Capsule $capsule = null;
    private int $shopId;

    protected function setUp(): void
    {
        self::$capsule ??= Database::boot(
            TestDatabase::dsn(),
        );
        DB::beginTransaction();
        $this->shopId = Shop::firstOrCreate([
            'name' => 'heal-order-test',
        ], [
            'base_url' => 'https://heal.test',
        ])->id;
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    /**
     * The non_product auto-heal used to run after the duplicate checks, so a book it
     * was about to delist still produced isbn_duplicate against its live twin — 27
     * open findings on humanitas pointed at books the same run had deactivated.
     */
    public function testABookTheRunDelistsDoesNotFireFindingsFirst(): void
    {
        $live = $this->book('https://heal.test/live');
        $this->url('https://heal.test/live', 'product', $live);
        $ghost = $this->book('https://heal.test/ghost');
        $this->url('https://heal.test/ghost', 'non_product', $ghost);

        $runId = DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'validate',
            'status' => 'running',
            'started_at' => Date::now('UTC'),
            'urls_processed' => 0,
            'items_added' => 0,
            'items_updated' => 0,
            'errors_4xx' => 0,
            'errors_5xx' => 0,
            'error_count' => 0,
        ], 'id');

        $database = Database::manager();
        $books = new ValidationRepository(new ValidationIssueRepository($database), $database);
        $counters = (new ValidateService($books, new ValidationChecks($books)))->run($this->shopId, $runId);

        self::assertArrayNotHasKey('isbn_duplicate', $counters);
        self::assertFalse((bool) DB::table('shop_books')->where('id', $ghost)->value('is_active'));
    }

    private function book(string $url): int
    {
        return DB::table('shop_books')->insertGetId([
            'shop_id' => $this->shopId,
            'url' => $url,
            'title' => 'Same Book',
            'author' => 'Same Author',
            'isbn' => '9786090901595',
            'year' => 2020,
            'type' => 'book',
            'price' => 10,
            'in_stock' => true,
            'is_active' => true,
            'match_status' => 'unmatched',
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ], 'id');
    }

    private function url(string $url, string $type, int $bookId): void
    {
        DB::table('discovered_urls')->insert([
            'shop_id' => $this->shopId,
            'url' => $url,
            'normalized_url' => $url,
            'source' => 'sitemap',
            'url_type' => $type,
            'fail_count' => 0,
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
            'shop_book_id' => $bookId,
        ]);
    }
}
