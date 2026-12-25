<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class CronJobMetrics
{
    /**
     * @param ?bool $lastSucceeded null when the job has not finished a run yet
     */
    public function __construct(
        public ?bool $lastSucceeded = null,
        public ?float $averageDuration = null,
    ) {
    }
}
