<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\Watchdog;
use App\Enums\RunEvent;
use App\Support\Database;
use App\Support\SuspendDetector;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordingLauncher;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;

final class WatchdogTest extends TestCase
{
    private static bool $booted = false;
    private int $shopId;

    protected function setUp(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl unavailable');
        }
        if (!self::$booted) {
            Database::boot($this->dsn());
            self::$booted = true;
        }

        $this->shopId = Typed::int(DB::table('shops')->where('name', 'watchdog-test')->value('id')
            ?? DB::table('shops')->insertGetId(
                [
                    'name' => 'watchdog-test',
                    'base_url' => 'https://watchdog.test',
                ],
                'id',
            ));
    }

    protected function tearDown(): void
    {
        $runIds = DB::table('scrape_runs')->where('shop_id', $this->shopId)->pluck('id');
        DB::table('scrape_run_events')->whereIn('run_id', $runIds)->delete();
        DB::table('scrape_runs')->where('shop_id', $this->shopId)->delete();
    }

    public function testTheHeartbeatTicksWhileTheParentIsBlocked(): void
    {
        $runId = $this->makeRun();
        $before = $this->heartbeat($runId);

        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            phase: 'scan',
            stallTimeout: 3600,
            heartbeatInterval: 0.5,
        );
        self::assertTrue($watchdog->start());

        Sleep::usleep(1_500_000);

        $watchdog->stop();

        self::assertNotSame($before, $this->heartbeat($runId), 'heartbeat never advanced');
    }

    public function testTheHeartbeatSurvivesADatabaseRestart(): void
    {
        $runId = $this->makeRun();
        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            phase: 'scan',
            stallTimeout: 3600,
            heartbeatInterval: 0.3,
        );
        self::assertTrue($watchdog->start());
        Sleep::usleep(600_000);

        $dropped = DB::select(
            "select pg_terminate_backend(pid) from pg_stat_activity
              where datname = current_database() and pid <> pg_backend_pid()
                and query like 'select status from scrape_runs where id = %'",
        );
        $before = $this->heartbeat($runId);
        Sleep::usleep(1_200_000);
        $watchdog->stop();

        self::assertNotSame([], $dropped, 'the watchdog had no connection to drop');
        self::assertNotSame($before, $this->heartbeat($runId), 'the watchdog never reconnected');
    }

    public function testAStallFailsTheRunAndMarksItResumable(): void
    {
        $runId = $this->makeRun();

        $signalled = false;
        pcntl_signal(SIGTERM, static function () use (&$signalled): void {
            $signalled = true;
        });

        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            phase: 'scan',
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

        $row = DB::table('scrape_runs')->where('id', $runId)->sole();
        self::assertSame('failed', $row->status);
        self::assertSame('stall_timeout', $row->close_reason);
        self::assertTrue(
            (bool) $row->resumable_after_failure,
            'the queue still holds valid work — the next run must adopt it',
        );
    }

    public function testOngoingActivityPreventsAStall(): void
    {
        $runId = $this->makeRun();

        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            phase: 'scan',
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
            'a progressing crawl was killed',
        );
    }

    public function testSilenceWhileTheMachineSleptIsNotAStall(): void
    {
        $runId = $this->makeRun();

        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            phase: 'scan',
            stallTimeout: 1,
            heartbeatInterval: 2.2,
            maxResumeAttempts: 0,
            suspend: new SuspendDetector(static fn (): int => 0),
        );
        self::assertTrue($watchdog->start());
        Sleep::usleep(3_000_000);
        $watchdog->stop();

        self::assertSame(
            'running',
            DB::table('scrape_runs')->where('id', $runId)->value('status'),
            'a laptop that slept through the timeout had its crawl failed on waking',
        );
    }

    public function testTheWatchdogStopsTickingOnceTheRunIsTerminal(): void
    {

        $runId = $this->makeRun('failed');

        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            phase: 'scan',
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

    public function testTheChildLeavesTheParentConnectionAndLockIntact(): void
    {
        $runId = $this->makeRun();
        $backendBefore = DB::scalar('select pg_backend_pid() as pid');
        self::assertTrue((bool) DB::scalar('select pg_try_advisory_lock(424242, 1) as locked'));

        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            phase: 'scan',
            stallTimeout: 3600,
            heartbeatInterval: 0.3,
        );
        self::assertTrue($watchdog->start());
        Sleep::usleep(700_000);
        $watchdog->stop();

        self::assertSame(
            $backendBefore,
            DB::scalar('select pg_backend_pid() as pid'),
            'the child closed the connection it shared with the parent',
        );
        self::assertTrue(
            (bool) DB::scalar('select pg_advisory_unlock(424242, 1) as released'),
            'the session lock was lost with the connection',
        );
    }

    public function testAStalledScanIsRestartedByAdoptingItsOwnQueue(): void
    {
        $runId = $this->makeRun();
        $record = tempnam(sys_get_temp_dir(), 'watchdog-spawn-');
        self::assertIsString($record);
        pcntl_signal(SIGTERM, static function (): void {});

        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            phase: 'scan',
            stallTimeout: 1,
            heartbeatInterval: 0.4,
            maxResumeAttempts: 3,
            launcher: new RecordingLauncher($record),
        );
        self::assertTrue($watchdog->start());
        for ($i = 0; $i < 25; $i++) {
            Sleep::usleep(100_000);
            pcntl_signal_dispatch();
        }
        $watchdog->stop();
        pcntl_signal(SIGTERM, SIG_DFL);

        $spawned = Typed::json(Typed::file($record));
        @unlink($record);
        self::assertSame([
            'phase' => 'scan',
            'shop' => 'watchdog-test',
            'strategy' => '',
            'role' => 'stall-resume',
            'adoptRunId' => $runId,
            'cronJobId' => null,
            'maxPages' => 0,
            'resumedAttempt' => 0,
        ], $spawned);
        self::assertSame(
            1,
            DB::table('scrape_run_events')->where('run_id', $runId)->where('event_type', RunEvent::Restarted->value)->count(),
        );
    }

    public function testAStalledDiscoverIsRestartedWithItsStrategy(): void
    {
        $runId = $this->makeRun();
        $record = tempnam(sys_get_temp_dir(), 'watchdog-spawn-');
        self::assertIsString($record);
        pcntl_signal(SIGTERM, static function (): void {});

        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            phase: 'discover',
            stallTimeout: 1,
            heartbeatInterval: 0.4,
            maxResumeAttempts: 3,
            strategy: 'categories',
            launcher: new RecordingLauncher($record),
            cronJobId: 7,
            maxPages: 3,
            resumedAttempt: 1,
        );
        self::assertTrue($watchdog->start());
        for ($i = 0; $i < 25; $i++) {
            Sleep::usleep(100_000);
            pcntl_signal_dispatch();
        }
        $watchdog->stop();
        pcntl_signal(SIGTERM, SIG_DFL);

        $spawned = Typed::json(Typed::file($record));
        @unlink($record);
        self::assertSame('discover', $spawned['phase'] ?? null);
        self::assertSame('categories', $spawned['strategy'] ?? null);
        self::assertNull($spawned['adoptRunId'] ?? null);
        self::assertSame(7, $spawned['cronJobId'] ?? null);
        self::assertSame(3, $spawned['maxPages'] ?? null);
        self::assertSame(2, $spawned['resumedAttempt'] ?? null);
    }

    public function testTheRestartCapCountsAttemptsMadeByEarlierDiscoverRuns(): void
    {
        $record = tempnam(sys_get_temp_dir(), 'watchdog-spawn-');
        self::assertIsString($record);
        pcntl_signal(SIGTERM, static function (): void {});

        $watchdog = new Watchdog(
            runId: $this->makeRun(),
            shop: 'watchdog-test',
            phase: 'discover',
            stallTimeout: 1,
            heartbeatInterval: 0.4,
            maxResumeAttempts: 3,
            strategy: 'categories',
            launcher: new RecordingLauncher($record),
            resumedAttempt: 3,
        );
        self::assertTrue($watchdog->start());
        for ($i = 0; $i < 25; $i++) {
            Sleep::usleep(100_000);
            pcntl_signal_dispatch();
        }
        $watchdog->stop();
        pcntl_signal(SIGTERM, SIG_DFL);

        self::assertSame('', (string) file_get_contents($record));
        @unlink($record);
    }

    public function testAChildThatCannotConnectIsReportedNotAssumed(): void
    {
        $runId = $this->makeRun();
        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            phase: 'scan',
            stallTimeout: 3600,
            heartbeatInterval: 0.3,
            dsn: 'postgresql://postgres:postgres@127.0.0.1:1/nowhere',
        );

        self::assertFalse($watchdog->start(), 'a child without a database cannot heartbeat, so the run is unsupervised');

        $watchdog->stop();
    }

    public function testTheMarkerFileIsCleanedUp(): void
    {
        $runId = $this->makeRun();
        $watchdog = new Watchdog(
            runId: $runId,
            shop: 'watchdog-test',
            phase: 'scan',
            stallTimeout: 3600,
            heartbeatInterval: 0.5,
        );
        $watchdog->start();
        $watchdog->recordActivity();
        self::assertFileExists($watchdog->markerPath());

        $watchdog->stop();

        self::assertFileDoesNotExist($watchdog->markerPath());
    }

    private function dsn(): string
    {
        return TestDatabase::dsn();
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
        $heartbeat = DB::table('scrape_runs')->where('id', $runId)->value('last_heartbeat');

        return $heartbeat === null ? null : Typed::string($heartbeat);
    }
}
