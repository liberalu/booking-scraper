<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\DTO\ReadModel\CronJobDetail;
use App\DTO\ReadModel\CronJobMetrics;
use App\DTO\ReadModel\CronJobStats;
use App\DTO\ReadModel\CronJobSummary;
use App\DTO\ReadModel\ScheduledJob;
use App\Models\CronJob;
use App\Models\ScrapeRun;
use App\Repositories\CronReadRepository;
use App\Support\CronTimetable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;

final readonly class CronReadService
{
    private const int UPCOMING_COUNT = 5;
    private const int HEATMAP_RUNS = 24;
    private const int RECENT_RUNS = 20;
    private const int DAY_HOURS = 24;
    private const int STATS_DAYS = 30;

    public function __construct(
        private CronReadRepository $cron,
    ) {
    }

    /**
     * @return list<CronJobSummary>
     */
    public function index(): array
    {
        $now = Date::now('UTC');
        $metrics = $this->cron->metrics();

        return array_map(static fn (CronJob $job): CronJobSummary => new CronJobSummary(
            job: $job,
            metrics: $metrics[CronReadRepository::metricsKey($job->shop_id, $job->runPhase())] ?? new CronJobMetrics(),
            next: $job->enabled ? CronTimetable::next($job->cron_expression, $now) : null,
            now: $now,
        ), $this->cron->jobs());
    }

    /**
     * @return list<ScheduledJob>
     */
    public function schedule(): array
    {
        $now = Date::now('UTC');

        return array_map(fn (CronJob $job): ScheduledJob => new ScheduledJob(
            job: $job,
            next: CronTimetable::next($job->cron_expression, $now),
            lastSuccess: $this->cron->lastCompletedRun($job)?->finished_at,
            now: $now,
        ), $this->cron->enabledJobs());
    }

    public function show(CronJob $job): CronJobDetail
    {
        $now = Date::now('UTC');

        return new CronJobDetail(
            job: $job,
            now: $now,
            upcoming: $job->enabled ? CronTimetable::upcoming($job->cron_expression, $now, self::UPCOMING_COUNT) : [],
            finished: $this->cron->lastFinishedRuns($job, self::HEATMAP_RUNS),
            recent: $this->cron->recentRuns($job, self::RECENT_RUNS),
            stats: $this->stats($job, $now),
        );
    }

    private function stats(CronJob $job, Carbon $now): CronJobStats
    {
        $runs = $this->cron->finishedRunsSince($job, $now->copy()->subDays(self::STATS_DAYS));
        $completed = array_filter($runs, static fn (ScrapeRun $run): bool => $run->isCompleted());
        $dayStart = $now->copy()->subHours(self::DAY_HOURS);
        $isLastDay = static fn (ScrapeRun $run): bool => $run->finished_at !== null && $run->finished_at->gte($dayStart);
        $durations = array_filter(
            array_map(static fn (ScrapeRun $run): ?float => $run->durationSeconds(), $completed),
            is_float(...),
        );

        return new CronJobStats(
            dayTotal: count(array_filter($runs, $isLastDay)),
            dayCompleted: count(array_filter($completed, $isLastDay)),
            successRate: $runs === [] ? null : round(count($completed) / count($runs) * 100, 1),
            averageDuration: $durations === [] ? null : array_sum($durations) / count($durations),
        );
    }
}
