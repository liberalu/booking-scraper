<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Repositories\ReaperRepository;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class ReaperRepositoryTest extends TestCase
{
    private int $shopId;
    private ReaperRepository $reaper;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $this->reaper = new ReaperRepository();
        $this->reaper->sweep();

        $this->shopId = DB::table('shops')->insertGetId([
            'name' => 'reaper-repository-test',
            'base_url' => 'https://reaper.test',
        ], 'id');
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    public function testSweepReportsEveryRunItKilledAndWhy(): void
    {
        $silent = $this->makeRun('running', 'scan', 600);
        $stopping = $this->makeRun('stopping', 'discover_sitemap', 600);
        $paused = $this->makeRun('paused', 'discover_graphql', ReaperRepository::PAUSED_RUN_SECONDS + 600);
        $this->makeRun('running', 'scan', 0);
        $this->makeRun('paused', 'scan', 600);

        $killed = $this->reaper->sweep();
        usort($killed, static fn (array $a, array $b): int => $a['run_id'] <=> $b['run_id']);

        self::assertSame(
            [
                [
                    'run_id' => $silent,
                    'shop' => 'reaper-repository-test',
                    'phase' => 'scan',
                    'close_reason' => 'heartbeat_timeout',
                ],
                [
                    'run_id' => $stopping,
                    'shop' => 'reaper-repository-test',
                    'phase' => 'discover_sitemap',
                    'close_reason' => 'stop_timeout',
                ],
                [
                    'run_id' => $paused,
                    'shop' => 'reaper-repository-test',
                    'phase' => 'discover_graphql',
                    'close_reason' => 'paused_timeout',
                ],
            ],
            $killed,
        );
    }

    public function testOrphanSweepCountsItemsAcrossFinishedAndLiveRuns(): void
    {
        $first = $this->makeRun('failed', 'scan', 0);
        $second = $this->makeRun('completed', 'scan', 0);
        $live = $this->makeRun('running', 'scan', 0);
        $this->processingItems($first, 1, 0);
        $this->processingItems($second, 2, 0);
        $this->processingItems($live, 4, 600);

        self::assertSame(7, $this->reaper->sweepOrphanedProcessingItems());
        self::assertSame(0, $this->reaper->sweepOrphanedProcessingItems());
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function claimedItems(): iterable
    {
        yield 'hung on a running run' => ['running', 600, 'failed'];
        yield 'hung on a paused run' => ['paused', 600, 'failed'];
        yield 'just claimed' => ['running', 0, 'processing'];
    }

    #[DataProvider('claimedItems')]
    public function testAnItemHeldTooLongOnALiveRunIsFailed(
        string $runStatus,
        int $claimedSecondsAgo,
        string $expected,
    ): void {
        $runId = $this->makeRun($runStatus, 'scan', 0);
        $this->processingItems($runId, 1, $claimedSecondsAgo);

        $this->reaper->sweepOrphanedProcessingItems();

        self::assertSame($expected, DB::table('scrape_url_items')->where('run_id', $runId)->value('status'));
        self::assertSame(
            $expected === 'failed' ? ['stuck_in_processing'] : [],
            DB::table('scrape_failures')->where('run_id', $runId)->pluck('error_reason')->all(),
        );
    }

    private function makeRun(string $status, string $phase, int $silentSeconds): int
    {
        return DB::table('scrape_runs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => $phase,
            'status' => $status,
            'started_at' => Date::now('UTC')->subDays(30),
            'last_heartbeat' => Date::now('UTC')->subSeconds($silentSeconds),
            'urls_processed' => 0,
        ], 'id');
    }

    private function processingItems(int $runId, int $count, int $claimedSecondsAgo): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('scrape_url_items')->insert([
                'run_id' => $runId,
                'shop_id' => $this->shopId,
                'url' => "https://reaper.test/{$i}",
                'status' => 'processing',
                'created_at' => Date::now('UTC'),
                'claimed_at' => Date::now('UTC')->subSeconds($claimedSecondsAgo),
            ]);
        }
    }
}
