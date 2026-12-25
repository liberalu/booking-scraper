<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

/**
 * How many URLs a run finished in the last `windowSeconds`.
 */
final readonly class RunRate
{
    public function __construct(
        public int $windowSeconds,
        public int $done,
        public int $failed,
    ) {
    }

    public function donePerMinute(): float
    {
        return $this->done / $this->windowSeconds * 60;
    }

    /**
     * @return array{window_s: int, done: int, failed: int}
     */
    public function toArray(): array
    {
        return [
            'window_s' => $this->windowSeconds,
            'done' => $this->done,
            'failed' => $this->failed,
        ];
    }
}
