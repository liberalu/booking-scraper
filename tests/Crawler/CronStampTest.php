<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Enums\ScanMode;
use App\Repositories\RunLifecycleRepository;
use App\Support\Database;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class CronStampTest extends TestCase
{
    private static bool $booted = false;
    private int $shopId;

    protected function setUp(): void
    {
        if (!self::$booted) {
            Database::boot(TestDatabase::dsn());
            self::$booted = true;
        }
        DB::beginTransaction();
        $this->shopId = DB::table('shops')->insertGetId(
            [
                'name' => 'stamp-test',
                'base_url' => 'https://stamp.test',
            ],
            'id',
        );
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    /**
     * Scan rows carry 'delta' in `strategy` as a label (see CronJob::launchStrategy),
     * while a scan run has no strategy at all. Matching on it left every scheduled
     * scan unstamped, so a scheduler restart re-fired the whole backlog.
     *
     * @param list<string> $stamped
     */
    #[DataProvider('scans')]
    public function testAScanStampsTheJobsWhoseWorkItDoes(?string $firedBy, ?ScanMode $covers, array $stamped): void
    {
        $jobs = [
            'delta' => $this->job('scan', 'delta'),
            'full' => $this->job('scan', null, '-a rescrape=true'),
            'discover' => $this->job('discover', 'sitemap'),
        ];

        new RunLifecycleRepository()->stampCronJob(
            $this->shopId,
            'scan',
            null,
            $firedBy === null ? null : $jobs[$firedBy],
            $covers,
        );

        self::assertSame($stamped, $this->stamped($jobs));
    }

    /**
     * @return iterable<string, array{?string, ?ScanMode, list<string>}>
     */
    public static function scans(): iterable
    {
        yield 'a full scan does the delta work too' => [null, ScanMode::Full, ['delta', 'full']];
        yield 'a delta scan leaves the full one due' => [null, ScanMode::Delta, ['delta']];
        yield 'a scan of a few URLs replaces nothing' => [null, null, []];
        yield 'the job that fired the run always counts' => ['full', null, ['full']];
    }

    public function testADiscoverStampsOnlyItsOwnStrategy(): void
    {
        $jobs = [
            'sitemap' => $this->job('discover', 'sitemap'),
            'categories' => $this->job('discover', 'categories'),
        ];

        new RunLifecycleRepository()->stampCronJob($this->shopId, 'discover', 'sitemap', null, ScanMode::Full);

        self::assertSame(['sitemap'], $this->stamped($jobs));
    }

    /**
     * @param array<string, int> $jobs
     * @return list<string>
     */
    private function stamped(array $jobs): array
    {
        $ids = DB::table('cron_jobs')->whereNotNull('last_run_at')->pluck('id')->all();

        return array_keys(array_filter($jobs, static fn (int $id): bool => in_array($id, $ids, true)));
    }

    private function job(string $phase, ?string $strategy, string $args = ''): int
    {
        return DB::table('cron_jobs')->insertGetId([
            'shop_id' => $this->shopId,
            'phase' => $phase,
            'strategy' => $strategy,
            'args' => $args,
            'cron_expression' => '0 3 * * *',
        ], 'id');
    }
}
