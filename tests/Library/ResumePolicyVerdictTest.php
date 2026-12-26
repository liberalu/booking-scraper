<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Enums\RunEvent;
use App\Runs\ResumePolicy;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class ResumePolicyVerdictTest extends TestCase
{
    private int $runId;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $shopId = DB::table('shops')->insertGetId([
            'name' => 'resume-policy-verdict-test',
            'base_url' => 'https://resume.test',
        ], 'id');
        $this->runId = DB::table('scrape_runs')->insertGetId([
            'shop_id' => $shopId,
            'phase' => 'scan',
            'status' => 'running',
            'started_at' => Date::now('UTC'),
            'urls_processed' => 0,
        ], 'id');
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    /**
     * @return iterable<string, array{int, list<int>, bool, int, string}>
     */
    public static function verdicts(): iterable
    {
        yield 'disabled' => [0, [], false, 0, 'auto-resume disabled'];
        yield 'first restart' => [3, [], true, 1, 'attempt 1/3'];
        yield 'last allowed restart' => [3, [10, 20], true, 3, 'attempt 3/3'];
        yield 'cap reached' => [
            2,
            [10, 20],
            false,
            2,
            'auto-resume cap reached (depth 2, max 2) — operator can Continue from the dashboard',
        ];
        yield 'no progress' => [
            10,
            [5, 5, 5],
            false,
            3,
            '2 consecutive zero-progress restarts (threshold 2) — the bug is structural, '
            . 'an operator must diagnose before continuing',
        ];
    }

    /**
     * @param list<int> $snapshots
     */
    #[DataProvider('verdicts')]
    public function testTheVerdictExplainsItself(
        int $maxAttempts,
        array $snapshots,
        bool $allowed,
        int $attempt,
        string $reason,
    ): void {
        $this->restarts($snapshots);

        self::assertSame(
            [
                'allowed' => $allowed,
                'attempt' => $attempt,
                'reason' => $reason,
            ],
            new ResumePolicy($maxAttempts)->evaluate($this->runId),
        );
    }

    /**
     * @return iterable<string, array{list<int|null>, int}>
     */
    public static function streaks(): iterable
    {
        yield 'never restarted' => [[], 0];
        yield 'restarted once' => [[5], 0];
        yield 'progress ends the streak' => [[5, 5, 5, 9, 9], 1];
        yield 'an older restart without a snapshot ends it' => [[null, 0, 0], 1];
        yield 'a newer restart without a snapshot ends it' => [[0, 0, null], 0];
    }

    /**
     * @param list<int|null> $snapshots
     */
    #[DataProvider('streaks')]
    public function testOnlyTheMostRecentStreakCounts(array $snapshots, int $expected): void
    {
        $this->restarts($snapshots);

        self::assertSame($expected, new ResumePolicy(10)->consecutiveZeroProgress($this->runId));
    }

    /**
     * @param list<int|null> $snapshots oldest first
     */
    private function restarts(array $snapshots): void
    {
        foreach ($snapshots as $snapshot) {
            DB::table('scrape_run_events')->insert([
                'run_id' => $this->runId,
                'event_type' => RunEvent::Restarted->value,
                'payload' => json_encode([
                    'urls_processed_snapshot' => $snapshot,
                ], JSON_THROW_ON_ERROR),
            ]);
        }
    }
}
