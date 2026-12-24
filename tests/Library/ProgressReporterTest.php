<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Runs\ProgressReporter;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;

final class ProgressReporterTest extends TestCase
{
    private const string MARK = 'progress-reporter-test';

    private ProgressReporter $progress;

    protected function setUp(): void
    {
        parent::setUp();
        Database::boot(TestDatabase::dsn());
        $this->progress = new ProgressReporter();
    }

    protected function tearDown(): void
    {
        $this->progress->reset();
        parent::tearDown();
    }

    #[Group('db')]
    public function testNothingIsWrittenBeforeTheTenthItem(): void
    {
        DB::beginTransaction();

        try {
            [, $runId] = $this->makeRun();
            $this->progress->bind($runId, static fn (array $t): int => $t['added']);

            for ($i = 1; $i <= 9; $i++) {
                $this->progress->tick([
                    'added' => $i,
                ]);
                self::assertSame(0, $this->processed($runId), "wrote on item {$i}");
            }
        } finally {
            DB::rollBack();
        }
    }

    #[Group('db')]
    public function testTheTenthItemWrites(): void
    {
        DB::beginTransaction();

        try {
            [, $runId] = $this->makeRun();
            $this->progress->bind($runId, static fn (array $t): int => $t['added']);

            for ($i = 1; $i <= 10; $i++) {
                $this->progress->tick([
                    'added' => $i,
                ]);
            }

            self::assertSame(10, $this->processed($runId));
        } finally {
            DB::rollBack();
        }
    }

    #[Group('db')]
    public function testItKeepsWritingEveryTenthItem(): void
    {
        DB::beginTransaction();

        try {
            [, $runId] = $this->makeRun();
            $this->progress->bind($runId, static fn (array $t): int => $t['added']);

            for ($i = 1; $i <= 25; $i++) {
                $this->progress->tick([
                    'added' => $i,
                ]);
            }

            self::assertSame(20, $this->processed($runId));
        } finally {
            DB::rollBack();
        }
    }

    #[Group('db')]
    public function testThePhaseFormulaDecidesWhatProcessedMeans(): void
    {

        DB::beginTransaction();

        try {
            [, $runId] = $this->makeRun();
            $tally = [
                'added' => 3,
                'updated' => 4,
                'non_product' => 5,
                'canonical' => 1,
            ];

            $this->progress->bind(
                $runId,
                static fn (array $t): int => $t['added'] + $t['updated'] + $t['non_product']
                    + ($t['canonical'] ?? 0),
            );
            $this->progress->flush($tally);
            self::assertSame(13, $this->processed($runId), 'serial-scan formula');

            $this->progress->bind(
                $runId,
                static fn (array $t): int => $t['added'] + $t['updated'] + ($t['canonical'] ?? 0),
            );
            $this->progress->flush($tally);
            self::assertSame(8, $this->processed($runId), 'roach-scan formula');
        } finally {
            DB::rollBack();
        }
    }

    #[Group('db')]
    public function testItAlsoWritesTheItemCountersAndAHeartbeat(): void
    {

        DB::beginTransaction();

        try {
            [, $runId] = $this->makeRun();
            DB::table('scrape_runs')->where('id', $runId)->update([
                'last_heartbeat' => null,
            ]);
            $this->progress->bind($runId, static fn (array $t): int => $t['added']);

            $this->progress->flush([
                'added' => 7,
                'updated' => 2,
                'failed' => 1,
            ]);

            $row = DB::table('scrape_runs')->where('id', $runId)->sole();
            self::assertSame(7, Typed::int($row->items_added));
            self::assertSame(2, Typed::int($row->items_updated));
            self::assertSame(1, Typed::int($row->error_count));
            self::assertNotNull($row->last_heartbeat);
        } finally {
            DB::rollBack();
        }
    }

    #[Group('db')]
    public function testAnUnboundReporterWritesNothing(): void
    {

        DB::beginTransaction();

        try {
            [, $runId] = $this->makeRun();
            $this->progress->reset();

            $this->progress->tick([
                'added' => 1,
            ]);
            $this->progress->flush([
                'added' => 99,
            ]);

            self::assertSame(0, $this->processed($runId));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @return array<int, int>
     */
    private function makeRun(): array
    {
        $shopId = Typed::int(DB::table('shops')->where('name', self::MARK)->value('id')
            ?? DB::table('shops')->insertGetId(
                [
                    'name' => self::MARK,
                    'base_url' => 'https://progress.test',
                ],
                'id',
            ));

        $runId = Typed::int(DB::scalar(
            "insert into scrape_runs (shop_id, phase, status, started_at, urls_total,
                 urls_processed, items_added, items_updated, errors_4xx, errors_5xx,
                 error_count)
             values (?, 'scan', 'running', now(), 100, 0, 0, 0, 0, 0, 0)
             returning id",
            [$shopId],
        ));

        return [$shopId, $runId];
    }

    private function processed(int $runId): int
    {
        return Typed::int(DB::table('scrape_runs')->where('id', $runId)->value('urls_processed'));
    }
}
