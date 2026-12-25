<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\CronJob;
use App\Support\CronPresenter;
use App\Support\RunPresenter;
use Illuminate\Support\Carbon;

final readonly class CronJobSummary
{
    /**
     * @param ?Carbon $next null for a disabled job
     */
    public function __construct(
        public CronJob $job,
        public CronJobMetrics $metrics,
        public ?Carbon $next,
        public Carbon $now,
    ) {
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->job->id,
            'name' => $this->job->label(),
            'shop' => $this->job->shop->name,
            'phase' => $this->job->phase,
            'strategy' => $this->job->strategy ?? '',
            'args' => $this->job->args,
            'cron' => $this->job->cron_expression,
            'enabled' => $this->job->enabled,
            'last' => RunPresenter::relative($this->job->last_run_at),
            'last_run_at' => RunPresenter::iso($this->job->last_run_at),
            'last_status' => $this->metrics->lastSucceeded === false ? CronPresenter::RESULT_FAIL : CronPresenter::RESULT_OK,
            'next' => CronPresenter::countdown($this->next, $this->now),
            'next_run_at' => RunPresenter::iso($this->next),
            'avg_dur' => CronPresenter::duration($this->metrics->averageDuration),
            'chain_to_id' => $this->job->chain_to_job_id,
            'chain_to_name' => $this->job->chainTo?->label(),
        ];
    }
}
