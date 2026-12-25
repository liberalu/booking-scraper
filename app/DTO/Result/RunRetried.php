<?php

declare(strict_types=1);

namespace App\DTO\Result;

/**
 * URLs of a run put back in its queue.
 */
final readonly class RunRetried
{
    public function __construct(
        public int $retried,
        public int $runId,
        public string $runStatus,
        public bool $isSpawned,
    ) {
    }

    /**
     * @return array{retried: int, run_id: int, run_status: string, spawned: bool}
     */
    public function toArray(): array
    {
        return [
            'retried' => $this->retried,
            'run_id' => $this->runId,
            'run_status' => $this->runStatus,
            'spawned' => $this->isSpawned,
        ];
    }
}
