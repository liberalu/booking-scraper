<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\CronJob;
use App\Support\RunPresenter;
use Illuminate\Support\Carbon;

final readonly class ScheduledJob
{
    public function __construct(
        public CronJob $job,
        public ?Carbon $next,
        public ?Carbon $lastSuccess,
        public Carbon $now,
    ) {
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'shop' => $this->job->shop->name,
            'phase' => $this->job->phase,
            'cron_expression' => $this->job->cron_expression,
            'next_run_at' => RunPresenter::iso($this->next),
            'next_run_in_s' => $this->next instanceof Carbon ? (int) $this->now->diffInSeconds($this->next, true) : null,
            'last_success_at' => RunPresenter::iso($this->lastSuccess),
            'last_run_at' => RunPresenter::iso($this->job->last_run_at),
        ];
    }
}
