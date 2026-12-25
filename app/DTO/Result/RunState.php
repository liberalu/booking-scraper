<?php

declare(strict_types=1);

namespace App\DTO\Result;

final readonly class RunState
{
    public function __construct(
        public int $runId,
        public string $status,
    ) {
    }

    /**
     * @return array{run_id: int, status: string}
     */
    public function toArray(): array
    {
        return [
            'run_id' => $this->runId,
            'status' => $this->status,
        ];
    }
}
