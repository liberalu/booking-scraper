<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\ScanMode;
use App\Models\CronJob;
use App\Support\CronSchedule;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Date;
use Tests\TestCase;

final class CronScheduleTest extends TestCase
{
    public function testAJobNeverRunIsDue(): void
    {
        $due = CronSchedule::due([$this->job(1, '0 2 * * *')], $this->at('2026-08-26 02:00:05'));

        self::assertCount(1, $due);
        self::assertSame('2026-08-26 02:00:00', $due[0]['due']->format('Y-m-d H:i:s'));
    }

    public function testAJobAlreadyRunForThisWindowIsNotDue(): void
    {
        $job = $this->job(1, '0 2 * * *', lastRun: '2026-08-26 02:00:03');

        self::assertSame([], CronSchedule::due([$job], $this->at('2026-08-26 02:30:00')));
    }

    public function testTheNextWindowIsDueAgain(): void
    {

        $job = $this->job(1, '0 2 * * *', lastRun: '2026-08-25 02:00:03');

        self::assertCount(1, CronSchedule::due([$job], $this->at('2026-08-26 02:00:01')));
    }

    public function testADisabledJobIsNeverDue(): void
    {
        $job = $this->job(1, '0 2 * * *', enabled: false);

        self::assertSame([], CronSchedule::due([$job], $this->at('2026-08-26 02:00:05')));
    }

    public function testAWindowThatHasNotArrivedYetIsNotDue(): void
    {

        $job = $this->job(1, '30 5 * * 0', lastRun: '2026-08-23 05:30:02');

        self::assertSame([], CronSchedule::due([$job], $this->at('2026-08-26 09:00:00')));
    }

    public function testAMissedWindowStillFiresLate(): void
    {

        $job = $this->job(1, '0 2 * * *', lastRun: '2026-08-25 02:00:02');

        $due = CronSchedule::due([$job], $this->at('2026-08-26 09:00:00'));

        self::assertCount(1, $due);
        self::assertSame('2026-08-26 02:00:00', $due[0]['due']->format('Y-m-d H:i:s'));
    }

    public function testAJobAlreadyFiredByThisProcessIsNotFiredAgain(): void
    {

        $job = $this->job(1, '0 2 * * *');
        $windowStart = $this->at('2026-08-26 02:00:00')->getTimestamp();

        self::assertSame([], CronSchedule::due([$job], $this->at('2026-08-26 02:00:30'), [
            1 => $windowStart,
        ]));
    }

    public function testBeingFiredForAnEarlierWindowDoesNotBlockALaterOne(): void
    {
        $job = $this->job(1, '0 2 * * *');
        $yesterday = $this->at('2026-08-25 02:00:00')->getTimestamp();

        self::assertCount(
            1,
            CronSchedule::due([$job], $this->at('2026-08-26 02:00:30'), [
                1 => $yesterday,
            ]),
        );
    }

    public function testABrokenExpressionIsSkippedNotThrown(): void
    {

        $jobs = [$this->job(1, 'not a cron line'), $this->job(2, '0 2 * * *')];

        $due = CronSchedule::due($jobs, $this->at('2026-08-26 02:00:05'));

        self::assertCount(1, $due);
        self::assertSame(2, $due[0]['job']->id);
    }

    public function testTheOldestDueWindowComesFirst(): void
    {

        $jobs = [
            $this->job(1, '0 8 * * *'),
            $this->job(2, '0 2 * * *'),
            $this->job(3, '0 5 * * *'),
        ];

        $due = CronSchedule::due($jobs, $this->at('2026-08-26 09:00:00'));

        self::assertSame([2, 3, 1], array_map(static fn (array $d): int => $d['job']->id, $due));
    }

    public function testRescrapeTrueBecomesAFullScan(): void
    {

        $job = $this->job(2, '0 1 2,16 * *', phase: 'scan', strategy: null, args: '-a rescrape=true');

        $due = CronSchedule::due([$job], $this->at('2026-09-02 01:00:05'));

        self::assertCount(1, $due);
        self::assertSame(ScanMode::Full, $due[0]['mode']);
        self::assertSame([], $due[0]['unknownArgs']);
    }

    public function testAScanJobLaunchesWithoutItsDisplayStrategy(): void
    {
        // cron_jobs.strategy is 'delta' on every scan row (the dashboard's label
        // for a delta scan); RunLaunchRequest rejects any strategy on a scan.
        self::assertSame('', $this->job(2, '0 3 * * *', phase: 'scan', strategy: 'delta')->launchStrategy());
        self::assertSame('sitemap', $this->job(1, '0 2 * * *')->launchStrategy());
    }

    public function testNoArgsMeansADeltaScan(): void
    {
        $job = $this->job(2, '0 3 * * *', phase: 'scan', strategy: 'delta');

        $due = CronSchedule::due([$job], $this->at('2026-08-26 03:00:05'));

        self::assertSame(ScanMode::Delta, $due[0]['mode']);
    }

    public function testAnUnrecognisedArgIsReportedRatherThanDropped(): void
    {

        $job = $this->job(2, '0 3 * * *', phase: 'scan', args: '-a max_urls=20 -a rescrape=true');

        $due = CronSchedule::due([$job], $this->at('2026-08-26 03:00:05'));

        self::assertSame(ScanMode::Full, $due[0]['mode']);
        self::assertSame(['max_urls=20'], $due[0]['unknownArgs']);
    }

    public function testExpressionsAreReadAsUtc(): void
    {

        $due = CronSchedule::previousDue('0 2 * * *', $this->at('2026-08-26 02:30:00'));

        self::assertNotNull($due);
        self::assertSame('2026-08-26 02:00:00 UTC', $due->format('Y-m-d H:i:s T'));
    }

    public function testALocalClockIsConvertedBeforeMatching(): void
    {

        $vilnius = new DateTimeImmutable('2026-08-26 04:30:00', new DateTimeZone('Europe/Vilnius'));

        $due = CronSchedule::previousDue('0 2 * * *', $vilnius);

        self::assertNotNull($due);
        self::assertSame('2026-08-25 02:00:00', $due->format('Y-m-d H:i:s'));
    }

    private function job(
        int $id,
        string $expression,
        ?string $lastRun = null,
        bool $enabled = true,
        string $phase = 'discover',
        ?string $strategy = 'sitemap',
        string $args = '',
    ): CronJob {
        $job = new CronJob();
        $job->id = $id;
        $job->shop_id = 1;
        $job->phase = $phase;
        $job->strategy = $strategy;
        $job->cron_expression = $expression;
        $job->enabled = $enabled;
        $job->args = $args;
        $job->last_run_at = $lastRun === null ? null : Date::parse($lastRun);

        return $job;
    }

    private function at(string $utc): DateTimeImmutable
    {
        return new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    }
}
