<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Repositories\ProgressReporterRepository;
use App\Runs\ProgressReporter;
use App\Support\Database;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class ProgressReporterCountersTest extends TestCase
{
    private const array STORED = [
        'urls_processed' => 90,
        'items_added' => 91,
        'items_updated' => 92,
        'error_count' => 93,
    ];

    private int $runId;

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();
        $shopId = DB::table('shops')->insertGetId([
            'name' => 'progress-reporter-counters-test',
            'base_url' => 'https://progress.test',
        ], 'id');
        $this->runId = DB::table('scrape_runs')->insertGetId([
            'shop_id' => $shopId,
            'phase' => 'scan',
            'status' => 'running',
            'started_at' => Date::now('UTC'),
            ...self::STORED,
        ], 'id');
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    /**
     * @return iterable<string, array{array<string, int>, array<string, int>, array{int, int, int, int}}>
     */
    public static function tallies(): iterable
    {
        $tally = [
            'added' => 7,
            'updated' => 5,
            'failed' => 3,
        ];
        $baseline = [
            'processed' => 100,
            'added' => 20,
            'updated' => 30,
            'failed' => 40,
        ];

        yield 'fresh run' => [$tally, [], [15, 7, 5, 3]];
        yield 'adopted run continues its counters' => [$tally, $baseline, [115, 27, 35, 43]];
        yield 'adopted run before its first item' => [[], $baseline, [100, 20, 30, 40]];
        yield 'nothing counted yet' => [[], [], [0, 0, 0, 0]];
    }

    /**
     * @param array<string, int> $tally
     * @param array<string, int> $baseline
     * @param array{int, int, int, int} $expected
     */
    #[DataProvider('tallies')]
    public function testCountersAreTheTallyOnTopOfTheBaseline(array $tally, array $baseline, array $expected): void
    {
        $progress = new ProgressReporter();
        $progress->bind($this->runId, static fn (array $t): int => array_sum($t), $baseline);

        $progress->flush($tally);

        self::assertSame(array_combine(array_keys(self::STORED), $expected), $this->counters());
    }

    public function testCountersMissingFromATallyAreStoredAsZero(): void
    {
        (new ProgressReporterRepository())->write($this->runId, 4, []);

        self::assertSame([4, 0, 0, 0], array_values($this->counters()));
    }

    public function testADryRunHasNoRowToWriteTo(): void
    {
        $progress = new ProgressReporter();
        $progress->bind(null, static fn (array $t): int => 1);

        $progress->flush([
            'added' => 1,
        ]);

        self::assertSame(self::STORED, $this->counters());
    }

    /**
     * @return array<mixed>
     */
    private function counters(): array
    {
        return (array) DB::table('scrape_runs')->where('id', $this->runId)->first(array_keys(self::STORED));
    }
}
