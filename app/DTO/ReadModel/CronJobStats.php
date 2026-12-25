<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class CronJobStats
{
    /**
     * @param ?float $successRate percent, null without a finished run
     */
    public function __construct(
        public int $dayTotal,
        public int $dayCompleted,
        public ?float $successRate,
        public ?float $averageDuration,
    ) {
    }
}
