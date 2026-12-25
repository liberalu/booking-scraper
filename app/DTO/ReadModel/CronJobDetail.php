<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\CronJob;
use App\Models\ScrapeRun;
use App\Support\CronPresenter;
use App\Support\RunPresenter;
use Illuminate\Support\Carbon;

final readonly class CronJobDetail
{
    /**
     * @param list<Carbon>    $upcoming
     * @param list<ScrapeRun> $finished newest first
     * @param list<ScrapeRun> $recent   newest first, unfinished included
     */
    public function __construct(
        public CronJob $job,
        public Carbon $now,
        public array $upcoming,
        public array $finished,
        public array $recent,
        public CronJobStats $stats,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $last = $this->finished[0] ?? null;

        return [
            'id' => $this->job->id,
            'name' => $this->job->label(),
            'shop' => $this->job->shop->name,
            'phase' => $this->job->phase,
            'strategy' => $this->job->strategy ?? '',
            'cron' => $this->job->cron_expression,
            'enabled' => $this->job->enabled,
            'last_run_at' => RunPresenter::iso($this->job->last_run_at),
            'chain_to_id' => $this->job->chain_to_job_id,
            'upcoming' => array_map(fn (Carbon $at): array => CronPresenter::firing($at, $this->now), $this->upcoming),
            'last24' => array_map(CronPresenter::result(...), array_reverse($this->finished)),
            'stats' => [
                'total_24h' => $this->stats->dayTotal,
                'ok_24h' => $this->stats->dayCompleted,
                'fail_24h' => $this->stats->dayTotal - $this->stats->dayCompleted,
                'success_rate_30d' => $this->stats->successRate,
                'avg_dur' => CronPresenter::duration($this->stats->averageDuration),
                'avg_dur_s' => $this->stats->averageDuration,
                'last_status' => $last instanceof ScrapeRun ? CronPresenter::result($last) : null,
                'last_run_ago' => RunPresenter::relative($last?->finished_at),
            ],
            'runs' => array_map($this->run(...), $this->recent),
        ];
    }

    /**
     * @return array<string, float|int|string|null>
     */
    private function run(ScrapeRun $run): array
    {
        $duration = $run->durationSeconds();

        return [
            'id' => $run->id,
            'started' => RunPresenter::relative($run->started_at),
            'started_at' => RunPresenter::iso($run->started_at),
            'dur' => CronPresenter::duration($duration),
            'dur_s' => $duration === null ? null : round($duration, 6),
            'items' => $run->items_added + $run->items_updated,
            'errors' => $run->error_count,
            'status' => RunPresenter::outcome($run->status, $run->close_reason),
        ];
    }
}
