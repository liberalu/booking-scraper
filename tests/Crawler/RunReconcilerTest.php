<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Runs\RunEvent;
use App\Runs\RunReconciler;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class RunReconcilerTest extends TestCase
{
    private static bool $booted = false;
    private int $shopId;

    protected function setUp(): void
    {
        if (!self::$booted) {
            Database::boot(
                TestDatabase::dsn(),
            );
            self::$booted = true;
        }
        DB::beginTransaction();

        DB::table('scrape_runs')->where('status', 'running')->update([
            'status' => 'completed',
        ]);

        $this->shopId = (int) (DB::table('shops')->where('name', 'reconcile-test')->value('id')
            ?? DB::table('shops')->insertGetId(
                [
                    'name' => 'reconcile-test',
                    'base_url' => 'https://reconcile.test',
                ],
                'id',
            ));
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testARunningOrphanIsFailedAndFlaggedResumable(): void
    {
        $runId = $this->makeRun('running');

        $orphans = (new RunReconciler())->markOrphansFailed();

        self::assertSame([[
            'id' => $runId,
            'shop' => 'reconcile-test',
            'phase' => 'scan',
        ]], $orphans);

        $row = DB::table('scrape_runs')->where('id', $runId)->first();
        self::assertSame('failed', $row->status);
        self::assertSame('orphan_on_boot', $row->close_reason);
        self::assertTrue(
            (bool) $row->resumable_after_failure,
            'an orphan did real work — its pending queue must survive',
        );
        self::assertNotNull($row->finished_at);
    }

    public function testTheTransitionIsRecordedOnTheTimeline(): void
    {

        $runId = $this->makeRun('running');

        (new RunReconciler())->markOrphansFailed();

        $event = DB::table('scrape_run_events')
            ->where('run_id', $runId)
            ->where('event_type', RunEvent::FAILED)
            ->first();
        self::assertNotNull($event);
        self::assertStringContainsString('orphan_on_boot', (string) $event->payload);
    }

    public function testTerminalAndPausedRunsAreUntouched(): void
    {

        $ids = [];
        foreach (['completed', 'failed', 'paused'] as $status) {
            $ids[$status] = $this->makeRun($status);
        }

        self::assertSame([], (new RunReconciler())->markOrphansFailed());

        foreach ($ids as $status => $id) {
            self::assertSame(
                $status,
                DB::table('scrape_runs')->where('id', $id)->value('status'),
            );
        }
    }

    public function testReconcilingWithNoOrphansIsANoOp(): void
    {
        self::assertSame([], (new RunReconciler())->markOrphansFailed());
    }

    private function makeRun(string $status): int
    {
        return DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'scan',
            'status' => $status,
            'started_at' => Date::now('UTC')->subHour(),
            'urls_processed' => 3,
            'items_added' => 0,
            'items_updated' => 0,
            'errors_4xx' => 0,
            'errors_5xx' => 0,
            'error_count' => 0,
        ], 'id');
    }
}
