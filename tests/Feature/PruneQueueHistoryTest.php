<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FixtureDatabase;
use Tests\Support\TestDatabase;
use Tests\TestCase;
use Tests\UsesTestDatabase;

#[Group('db')]
final class PruneQueueHistoryTest extends TestCase
{
    use UsesTestDatabase;

    private int $shopId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTestDatabase(FixtureDatabase::ensure(
            TestDatabase::dsn(),
            recreate: true,
        ));
        DB::beginTransaction();
        $this->shopId = DB::table('shops')->insertGetId(
            [
                'name' => 'prune-test',
                'base_url' => 'https://prune.test',
            ],
            'id',
        );
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function testWithoutDeleteItOnlyReports(): void
    {
        $old = $this->plantRun('completed', daysAgo: 100);

        $this->pendingCommand('runs:prune-queue')
            ->expectsOutputToContain('2 queue row(s) and 1 failure record(s)')
            ->assertExitCode(0);

        self::assertSame(2, $this->queued($old));
    }

    public function testDeleteRemovesTheRowsOfOldFinishedRunsAndNothingElse(): void
    {
        $completed = $this->plantRun('completed', daysAgo: 100);
        $failed = $this->plantRun('failed', daysAgo: 100);
        $kept = [
            $this->plantRun('completed', daysAgo: 80),
            $this->plantRun('running', daysAgo: 100),
            $this->plantRun('stopping', daysAgo: 100),
            $this->plantRun('paused', daysAgo: 100),
        ];

        $this->pendingCommand('runs:prune-queue --delete')->assertExitCode(0);

        foreach ([$completed, $failed] as $runId) {
            self::assertSame(0, $this->queued($runId));
            self::assertTrue(DB::table('scrape_runs')->where('id', $runId)->exists());
        }
        foreach ($kept as $runId) {
            self::assertSame(2, $this->queued($runId));
            self::assertSame(1, DB::table('scrape_failures')->where('run_id', $runId)->count());
        }
    }

    public function testDaysMovesTheCutoff(): void
    {
        $run = $this->plantRun('completed', daysAgo: 80);

        $this->pendingCommand('runs:prune-queue --days=60 --delete')->assertExitCode(0);

        self::assertSame(0, $this->queued($run));
    }

    #[DataProvider('unsafeDays')]
    public function testACutoffThatIsNotASafeNumberOfDaysIsRefused(string $days): void
    {
        $run = $this->plantRun('completed', daysAgo: 100);

        $this->pendingCommand("runs:prune-queue --days={$days} --delete")->assertExitCode(2);

        self::assertSame(2, $this->queued($run));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeDays(): iterable
    {
        yield 'not a number' => ['abc'];
        yield 'zero' => ['0'];
        yield 'shorter than a run stays resumable' => ['6'];
    }

    private function queued(int $runId): int
    {
        return DB::table('scrape_url_items')->where('run_id', $runId)->count();
    }

    private function plantRun(string $status, int $daysAgo): int
    {
        $at = Date::now('UTC')->subDays($daysAgo);
        $runId = DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => 'scan',
            'status' => $status,
            'urls_processed' => 2,
            'started_at' => $at,
            'finished_at' => in_array($status, ['completed', 'failed'], true) ? $at : null,
        ], 'id');
        $itemId = null;
        foreach (['done', 'failed'] as $itemStatus) {
            $itemId = DB::table('scrape_url_items')->insertGetId([
                'run_id' => $runId,
                'shop_id' => $this->shopId,
                'url' => "https://prune.test/{$itemStatus}",
                'status' => $itemStatus,
                'created_at' => $at,
            ], 'id');
        }
        DB::table('scrape_failures')->insert([
            'scrape_url_item_id' => $itemId,
            'run_id' => $runId,
            'shop_id' => $this->shopId,
            'url' => 'https://prune.test/failed',
            'occurred_at' => $at,
            'error_reason' => 'http_500',
            'lifecycle_state' => 'resolved',
        ]);

        return $runId;
    }
}
