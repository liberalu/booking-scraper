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
use Tests\Support\Typed;

final class ValidateServiceGatesTest extends TestCase
{
    private static ?Capsule $capsule = null;
    private int $shopId;

    protected function setUp(): void
    {
        self::$capsule ??= Database::boot(
            TestDatabase::dsn(),
        );
        DB::beginTransaction();

        $this->shopId = Shop::firstOrCreate(
            [
                'name' => 'gates-test',
            ],
            [
                'base_url' => 'https://gates.test',
            ],
        )->id;
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testNoCheckFiresOnAFullyDelistedShop(): void
    {

        foreach ([1, 2] as $n) {
            $id = DB::table('shop_books')->insertGetId([
                'shop_id' => $this->shopId,
                'url' => "https://gates.test/completely-different-slug-{$n}",
                'title' => 'Nothing In Common Here',
                'author' => null,
                'isbn' => '9786090901595',
                'sku' => "GATES-SKU-{$n}",
                'year' => 1200,
                'format' => '17x24',
                'type' => 'book',
                'price' => null,
                'in_stock' => true,
                'is_active' => false,
                'match_status' => 'unmatched',
                'first_seen_at' => Date::now('UTC')->subYears(2),
                'last_seen_at' => Date::now('UTC')->subYears(2),
            ], 'id');

            DB::table('discovered_urls')->insert([
                'shop_id' => $this->shopId,
                'url' => "https://gates.test/alias-{$n}",
                'normalized_url' => "https://gates.test/alias-{$n}",
                'source' => 'sitemap',
                'url_type' => 'unreachable',
                'fail_count' => 5,
                'first_seen_at' => Date::now('UTC'),
                'last_seen_at' => Date::now('UTC'),
                'shop_book_id' => $id,
            ]);
        }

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

        $counters = $this->service()->run($this->shopId, $runId);

        self::assertSame(
            [],
            $counters,
            'a delisted row is not a data-quality problem — some check is missing its gate',
        );
    }

    public function testAnActiveVersionOfTheSameRowDoesFire(): void
    {

        $id = DB::table('shop_books')->insertGetId([
            'shop_id' => $this->shopId,
            'url' => 'https://gates.test/completely-different-slug',
            'title' => 'Nothing In Common Here',
            'isbn' => '9786090901595',
            'year' => 1200,
            'format' => '17x24',
            'type' => 'book',
            'price' => null,
            'in_stock' => true,
            'is_active' => true,
            'match_status' => 'unmatched',
            'first_seen_at' => Date::now('UTC'),
            'last_seen_at' => Date::now('UTC'),
        ], 'id');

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

        $counters = $this->service()->run($this->shopId, $runId);

        self::assertArrayHasKey('year_out_of_range', $counters);
        self::assertArrayHasKey('format_is_dimensions', $counters);
        self::assertArrayHasKey('slug_title_mismatch', $counters);
        self::assertArrayHasKey('active_no_price', $counters);

        self::assertSame($id, Typed::int(DB::table('validation_issues')
            ->where('shop_id', $this->shopId)
            ->where('issue', 'year_out_of_range')
            ->value('shop_book_id')));
    }

    private function service(): ValidateService
    {
        $database = Database::manager();

        $books = new ValidationRepository(new ValidationIssueRepository($database), $database);

        return new ValidateService($books, new ValidationChecks($books));
    }
}
