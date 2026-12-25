<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\DTO\ReadModel\CronJobSummary;
use App\Models\CronJob;
use App\Services\Scheduling\CronReadService;

final readonly class CronQuery
{
    public function __construct(
        private CronReadService $jobs,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function index(): array
    {
        return [
            'jobs' => array_map(static fn (CronJobSummary $job): array => $job->toArray(), $this->jobs->index()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(CronJob $job): array
    {
        return $this->jobs->show($job)->toArray();
    }
}
