<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\Watchdog;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\TestCase;

final class WatchdogTest extends TestCase
{
    private static bool $booted = false;

    private int $shopId;

    protected function setUp(): void
    {
        if (! function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl unavailable');
        }
        if (! self::$booted) {
            Database::boot($this->dsn());
            self::$booted = true;
        }

        $this->shopId = (int) (DB::table('shops')->where('name', 'watchdog-test')->value('id')
            ?? DB::table('shops')->insertGetId(
                ['name' => 'watchdog-test', 'base_url' => 'https://watchdog.test'],
                'id'
            ));
    }

    protected function tearDown(): void
    {
        $runIds = DB::table('scrape_runs')->where('shop_id', $this->shopId)->pluck('id');
        DB::table('scrape_run_events')->whereIn('run_id', $runIds)->delete();
        DB::table('scrape_runs')->where('shop_id', $this->shopId)->delete();
    }

    private function dsn(): string
    {
        return getenv('TEST_DATABASE_URL')
            ?: 'postgresql://postgres:postgres@localhost:5433/book_scraper_php_test';
    }

    private function makeRun(string $status = 'running'): int
    {
        return DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'scan',
            'status' => $status,
            'started_at' => Date::now('UTC'),

            'last_heartbeat' => Date::now('UTC')->subHour(),
            'urls_processed' => 0,
            'items_added' => 0,
            'items_updated' => 0,
            'errors_4xx' => 0,
            'errors_5xx' => 0,
            'error_count' => 0,
        ], 'id');
    }

    private function heartbeat(int $runId): ?string
    {
        return DB::table('scrape_runs')->where('id', $runId)->value('last_heartbeat');
    }

    public function test_the_heartbeat_ticks_while_the_parent_is_blocked(): void
    {
        $runId = $this->makeRun();
        $before = $this->heartbeat($runId);

        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            stallTimeout: 3600,
            heartbeatInterval: 0.5,
        );
        self::assertTrue($watchdog->start());

        Sleep::usleep(1_500_000);

        $watchdog->stop();

        self::assertNotSame($before, $this->heartbeat($runId), 'heartbeat never advanced');
    }

    public function test_a_stall_fails_the_run_and_marks_it_resumable(): void
    {
        $runId = $this->makeRun();

        $signalled = false;
        pcntl_signal(SIGTERM, static function () use (&$signalled): void {
            $signalled = true;
        });

        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            stallTimeout: 1,
            heartbeatInterval: 0.4,
            maxResumeAttempts: 0,
        );
        self::assertTrue($watchdog->start());

        for ($i = 0; $i < 25; $i++) {
            Sleep::usleep(100_000);
            pcntl_signal_dispatch();
        }
        $watchdog->stop();
        pcntl_signal(SIGTERM, SIG_DFL);

        self::assertTrue($signalled, 'the watchdog must signal the parent to stop crawling');

        $row = DB::table('scrape_runs')->where('id', $runId)->first();
        self::assertSame('failed', $row->status);
        self::assertSame('stall_timeout', $row->close_reason);
        self::assertTrue(
            (bool) $row->resumable_after_failure,
            'the queue still holds valid work — the next run must adopt it'
        );
    }

    public function test_a_stall_relaunches_the_same_command_and_logs_it(): void
    {
        $command = $this->stallAndCaptureRelaunch(restartDepth: 1, maxAttempts: 3);

        self::assertStringContainsString(
            'crawler:run discover --shop=watchdog-test --strategy=graphql --resumed-attempt=2',
            $command,
        );
    }

    public function test_the_restart_cap_counts_attempts_made_by_earlier_runs(): void
    {
        // A restarted discover is a new run row, so the row alone says "0 restarts".
        self::assertSame('', $this->stallAndCaptureRelaunch(restartDepth: 3, maxAttempts: 3));
    }

    private function stallAndCaptureRelaunch(int $restartDepth, int $maxAttempts): string
    {
        $dir = sys_get_temp_dir().'/watchdog-relaunch-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/php', "#!/bin/sh\necho \"\$@\"\n");
        chmod($dir.'/php', 0700);
        putenv("SPAWN_LOG_DIR={$dir}");
        putenv("CRAWLER_PHP_BINARY={$dir}/php");
        pcntl_signal(SIGTERM, static function (): void {});

        try {
            $watchdog = new Watchdog(
                runId: $this->makeRun(),
                shop: 'watchdog-test',
                stallTimeout: 1,
                heartbeatInterval: 0.3,
                maxResumeAttempts: $maxAttempts,
                restartArguments: ['discover', '--shop=watchdog-test', '--strategy=graphql'],
                resumedAttempt: $restartDepth,
            );
            self::assertTrue($watchdog->start());
            for ($i = 0; $i < 30; $i++) {
                Sleep::usleep(100_000);
                pcntl_signal_dispatch();
            }
            $watchdog->stop();

            $logs = glob($dir.'/spawn-*-stall-resume-watchdog-test.log') ?: [];

            return $logs === [] ? '' : (string) file_get_contents($logs[0]);
        } finally {
            pcntl_signal(SIGTERM, SIG_DFL);
            putenv('SPAWN_LOG_DIR');
            putenv('CRAWLER_PHP_BINARY');
            array_map(unlink(...), glob($dir.'/*') ?: []);
            rmdir($dir);
        }
    }

    public function test_ongoing_activity_prevents_a_stall(): void
    {
        $runId = $this->makeRun();

        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            stallTimeout: 1,
            heartbeatInterval: 0.3,
            maxResumeAttempts: 0,
        );
        self::assertTrue($watchdog->start());

        for ($i = 0; $i < 8; $i++) {
            $watchdog->recordActivity();
            Sleep::usleep(300_000);
        }
        $watchdog->stop();

        self::assertSame(
            'running',
            DB::table('scrape_runs')->where('id', $runId)->value('status'),
            'a progressing crawl was killed'
        );
    }

    public function test_the_watchdog_stops_ticking_once_the_run_is_terminal(): void
    {

        $runId = $this->makeRun('failed');

        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            stallTimeout: 3600,
            heartbeatInterval: 0.3,
        );
        $watchdog->start();
        Sleep::usleep(900_000);
        $before = $this->heartbeat($runId);
        Sleep::usleep(900_000);
        $watchdog->stop();

        self::assertSame($before, $this->heartbeat($runId), 'kept ticking a terminal run');
    }

    public function test_the_marker_file_is_cleaned_up(): void
    {
        $runId = $this->makeRun();
        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            stallTimeout: 3600,
            heartbeatInterval: 0.5,
        );
        $watchdog->start();
        $watchdog->recordActivity();
        self::assertFileExists($watchdog->markerPath());

        $watchdog->stop();

        self::assertFileDoesNotExist($watchdog->markerPath());
    }
}
