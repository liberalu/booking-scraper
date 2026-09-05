<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Repositories\RunLifecycleRepository;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

final class CronStampTest extends TestCase
{
    private static bool $booted = false;

    private int $shopId;

    protected function setUp(): void
    {
        if (! self::$booted) {
            $dsn = getenv('TEST_DATABASE_URL');
            Database::boot(is_string($dsn) && $dsn !== ''
                ? $dsn
                : 'postgresql://postgres:postgres@localhost:5433/book_scraper_php_test');
            self::$booted = true;
        }
        DB::beginTransaction();
        $this->shopId = DB::table('shops')->insertGetId(
            ['name' => 'stamp-test', 'base_url' => 'https://stamp.test'],
            'id'
        );
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    /**
     * Scan rows carry 'delta' in `strategy` as a label (see CronJob::launchStrategy),
     * while a scan run has no strategy at all. Matching on it left every scheduled
     * scan unstamped, so a scheduler restart re-fired the whole backlog.
     */
    public function test_a_scan_stamps_every_scan_job_of_the_shop_whatever_its_label(): void
    {
        $delta = $this->job('scan', 'delta');
        $rescrape = $this->job('scan', null);
        $discover = $this->job('discover', 'sitemap');

        (new RunLifecycleRepository)->stampCronJob($this->shopId, 'scan', null);

        self::assertNotNull(DB::table('cron_jobs')->where('id', $delta)->value('last_run_at'));
        self::assertNotNull(DB::table('cron_jobs')->where('id', $rescrape)->value('last_run_at'));
        self::assertNull(DB::table('cron_jobs')->where('id', $discover)->value('last_run_at'));
    }

    public function test_a_discover_stamps_only_its_own_strategy(): void
    {
        $sitemap = $this->job('discover', 'sitemap');
        $categories = $this->job('discover', 'categories');

        (new RunLifecycleRepository)->stampCronJob($this->shopId, 'discover', 'sitemap');

        self::assertNotNull(DB::table('cron_jobs')->where('id', $sitemap)->value('last_run_at'));
        self::assertNull(DB::table('cron_jobs')->where('id', $categories)->value('last_run_at'));
    }

    private function job(string $phase, ?string $strategy): int
    {
        return DB::table('cron_jobs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => $phase,
            'strategy' => $strategy,
            'cron_expression' => '0 3 * * *',
        ], 'id');
    }
}
