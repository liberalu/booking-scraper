<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Enums\ScanMode;
use App\Models\CronJob;
use App\Support\CronSchedule;
use App\Support\Database;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Date;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestDatabase;

final class CronScheduleDueJobsTest extends TestCase
{
    private const string WINDOW = '2026-08-26 02:00:00';

    protected function setUp(): void
    {
        Database::boot(TestDatabase::dsn());
    }

    public function testAJobThatIsNotDueDoesNotHoldBackTheOnesAfterIt(): void
    {
        $jobs = [
            $this->job(1, enabled: false),
            $this->job(2, lastRun: '2026-08-26 02:00:01'),
            $this->job(3),
            $this->job(4),
        ];

        $due = CronSchedule::due($jobs, $this->at('2026-08-26 02:30:00'), [
            3 => $this->at(self::WINDOW)->getTimestamp(),
        ]);

        self::assertSame([4], array_map(static fn (array $entry): int => $entry['job']->id, $due));
    }

    public function testARunStartedExactlyOnTheWindowCoversIt(): void
    {
        self::assertSame([], CronSchedule::due(
            [$this->job(1, lastRun: self::WINDOW)],
            $this->at('2026-08-26 02:30:00'),
        ));
    }

    /**
     * @return iterable<string, array{string, array{unknown: list<string>, mode?: ScanMode}}>
     */
    public static function arguments(): iterable
    {
        yield 'none' => ['', [
            'unknown' => [],
        ]];
        yield 'full scan' => ['-a rescrape=true', [
            'unknown' => [],
            'mode' => ScanMode::Full,
        ]];
        yield 'delta scan' => ['-a rescrape=false', [
            'unknown' => [],
            'mode' => ScanMode::Delta,
        ]];
        yield 'surrounding whitespace' => ["  -a  rescrape=true\n", [
            'unknown' => [],
            'mode' => ScanMode::Full,
        ]];
        yield 'unknown after a known one' => ['-a rescrape=true -a max_urls=20', [
            'unknown' => ['max_urls=20'],
            'mode' => ScanMode::Full,
        ]];
        yield 'several unknown' => ['-a max_urls=20 --verbose', [
            'unknown' => ['max_urls=20', '--verbose'],
        ]];
    }

    /**
     * @param array{unknown: list<string>, mode?: ScanMode} $expected
     */
    #[DataProvider('arguments')]
    public function testTranslatesTheStoredArguments(string $args, array $expected): void
    {
        self::assertSame($expected, CronSchedule::translateArgs($args));
    }

    private function job(int $id, bool $enabled = true, ?string $lastRun = null): CronJob
    {
        $job = new CronJob();
        $job->id = $id;
        $job->cron_expression = '0 2 * * *';
        $job->enabled = $enabled;
        $job->last_run_at = $lastRun === null ? null : Date::parse($lastRun, 'UTC');

        return $job;
    }

    private function at(string $utc): DateTimeImmutable
    {
        return new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    }
}
