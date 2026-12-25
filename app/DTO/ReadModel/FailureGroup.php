<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

/**
 * The failed URLs of one run that share an error reason and an HTTP status.
 */
final readonly class FailureGroup
{
    private const string UNKNOWN_REASON = 'unknown';

    /**
     * @param list<FailureExample> $examples
     */
    public function __construct(
        public ?string $reason,
        public ?int $httpStatus,
        public int $unacknowledged,
        public int $acknowledged,
        public int $recurringInRuns,
        public int $maxAttempts,
        public int $capped,
        public array $examples,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(bool $includeAcknowledged): array
    {
        return [
            'reason' => $this->reason,
            'reason_display' => $this->reason ?? self::UNKNOWN_REASON,
            'reason_is_null' => $this->reason === null,
            'http' => $this->httpStatus,
            'http_is_null' => $this->httpStatus === null,
            'count' => $includeAcknowledged ? $this->unacknowledged + $this->acknowledged : $this->unacknowledged,
            'unacked_count' => $this->unacknowledged,
            'acked_count' => $this->acknowledged,
            'recurring_in_runs' => $this->recurringInRuns,
            'max_attempts' => $this->maxAttempts,
            'capped_count' => $this->capped,
            'examples' => array_map(static fn (FailureExample $example): array => $example->toArray(), $this->examples),
        ];
    }
}
