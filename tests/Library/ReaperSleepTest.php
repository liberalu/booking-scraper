<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Runs\Reaper;
use App\Support\Database;
use App\Support\SuspendDetector;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class ReaperSleepTest extends TestCase
{
    public function testACrawlGetsOneSweepToWakeUpAfterTheMachineSlept(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();

        try {
            $runId = DB::table('scrape_runs')->insertGetId([
                'shop_id' => DB::table('shops')->insertGetId([
                    'name' => 'reaper-sleep-test',
                    'base_url' => 'https://sleep.test',
                ], 'id'),
                'phase' => 'scan',
                'status' => 'running',
                'started_at' => Date::now('UTC')->subHour(),
                'last_heartbeat' => Date::now('UTC'),
                'urls_processed' => 0,
                'error_count' => 0,
            ], 'id');
            $asleep = 0;
            $reaper = new Reaper(suspend: new SuspendDetector(static function () use (&$asleep): int {
                return hrtime(true) - $asleep;
            }));
            self::assertNotContains($runId, array_column($reaper->sweep(), 'run_id'));

            $asleep = 300_000_000_000;
            DB::table('scrape_runs')->where('id', $runId)->update([
                'last_heartbeat' => Date::now('UTC')->subMinutes(5),
            ]);

            self::assertSame([], $reaper->sweep());
            self::assertContains($runId, array_column($reaper->sweep(), 'run_id'), 'a crawl that stays silent is dead');
        } finally {
            DB::rollBack();
        }
    }
}
