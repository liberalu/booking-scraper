<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\DTO\ReadModel\ScheduledJob;
use App\Services\Scheduling\CronReadService;

final readonly class ScheduleQuery
{
    public function __construct(
        private CronReadService $jobs,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        return [
            'items' => array_map(static fn (ScheduledJob $job): array => $job->toArray(), $this->jobs->schedule()),
        ];
    }
}
