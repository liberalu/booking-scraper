<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ScrapeRun;
use App\Repositories\OverviewReadRepository;
use App\Repositories\RunDetailReadRepository;
use App\Repositories\ShopReadRepository;
use App\Support\RunPresenter;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FixtureDatabase;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;
use Tests\TestCase;
use Tests\UsesTestDatabase;

final class StoppedRunOutcomeTest extends TestCase
{
    use UsesTestDatabase;

    #[DataProvider('endings')]
    public function testOnlyADeliberateStopIsToldApartFromAFailure(
        string $status,
        ?string $closeReason,
        string $outcome,
    ): void {
        self::assertSame($outcome, RunPresenter::outcome($status, $closeReason));
    }

    /**
     * @return iterable<string, array{string, ?string, string}>
     */
    public static function endings(): iterable
    {
        yield 'stop signal' => ['failed', 'stopped', 'stopped'];
        yield 'stop button' => ['failed', 'stopped_by_operator', 'stopped'];
        yield 'stop of a dead process' => ['failed', 'stop_timeout', 'stopped'];
        yield 'stall' => ['failed', 'stall_timeout', 'failed'];
        yield 'no reason' => ['failed', null, 'failed'];
        yield 'stopped once, then finished' => ['completed', 'stopped', 'completed'];
        yield 'continued after a stop' => ['running', 'stopped', 'running'];
    }

    #[Group('db')]
    public function testAShopWhoseLastRunWasStoppedIsNotReportedAsFailing(): void
    {
        $this->useTestDatabase(FixtureDatabase::ensure(
            TestDatabase::dsn(),
            recreate: true,
        ));
        DB::beginTransaction();

        try {
            $shopId = DB::table('shops')->insertGetId(
                [
                    'name' => 'stopped-test',
                    'base_url' => 'https://stopped.test',
                ],
                'id',
            );
            $runId = DB::table('scrape_runs')->insertGetId([
                'shop_id' => $shopId,
                'phase' => 'scan',
                'status' => 'failed',
                'close_reason' => 'stopped',
                'urls_processed' => 0,
                'started_at' => Date::now('UTC'),
                'finished_at' => Date::now('UTC'),
            ], 'id');

            foreach ([(new ShopReadRepository())->index()['shops'], (new OverviewReadRepository())()['shops']] as $shops) {
                self::assertSame('stopped', array_column(Typed::array($shops), 'last_run_status', 'name')['stopped-test']);
            }
            $detail = resolve(RunDetailReadRepository::class)->show(ScrapeRun::findOrFail($runId));
            self::assertSame('stopped', $detail['close_reason']);
        } finally {
            DB::rollBack();
        }
    }

    public function testTheDashboardUsesTheSameStopReasons(): void
    {
        $source = file_get_contents(base_path('public/static/hifi/hf-ui.jsx'));
        self::assertIsString($source);
        self::assertSame(1, preg_match('/const STOP_REASONS = \[([^\]]*)\]/', $source, $match));
        preg_match_all('/"([^"]+)"/', $match[1], $reasons);

        self::assertNotSame([], $reasons[1]);
        foreach ($reasons[1] as $reason) {
            self::assertSame('stopped', RunPresenter::outcome('failed', $reason));
        }
        self::assertCount(3, $reasons[1]);
    }
}
