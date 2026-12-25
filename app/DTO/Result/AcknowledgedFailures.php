<?php

declare(strict_types=1);

namespace App\DTO\Result;

/**
 * How many failures were acknowledged, and by which filters.
 */
final readonly class AcknowledgedFailures
{
    public function __construct(
        public int $count,
        public int $runId,
        public ?string $errorReason,
        public ?int $httpStatus,
    ) {
    }

    /**
     * @return array{acknowledged: int, run_id: int, error_reason: string|null, http_status: int|null}
     */
    public function toArray(): array
    {
        return [
            'acknowledged' => $this->count,
            'run_id' => $this->runId,
            'error_reason' => $this->errorReason,
            'http_status' => $this->httpStatus,
        ];
    }
}
