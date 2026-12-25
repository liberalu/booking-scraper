<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class RepeatedFailure
{
    public function __construct(
        public string $shop,
        public string $phase,
        public int $count,
        public string $errorReason,
        public int $latestRunId,
    ) {
    }

    /**
     * @return array{shop: string, phase: string, count: int, error_reason: string, latest_run_id: int}
     */
    public function toArray(): array
    {
        return [
            'shop' => $this->shop,
            'phase' => $this->phase,
            'count' => $this->count,
            'error_reason' => $this->errorReason,
            'latest_run_id' => $this->latestRunId,
        ];
    }
}
