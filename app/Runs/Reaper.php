<?php

declare(strict_types=1);

namespace App\Runs;

use App\Repositories\ReaperRepository;
use App\Support\SuspendDetector;

final readonly class Reaper
{
    public const int DEAD_RUN_SECONDS = ReaperRepository::DEAD_RUN_SECONDS;
    public const int STUCK_ROW_THRESHOLD_S = ReaperRepository::STUCK_ROW_THRESHOLD_S;
    public const int PAUSED_RUN_SECONDS = ReaperRepository::PAUSED_RUN_SECONDS;
    public const int RESUMABLE_RETENTION_SECONDS = ReaperRepository::RESUMABLE_RETENTION_SECONDS;

    public function __construct(
        private ReaperRepository $repository = new ReaperRepository(),
        private SuspendDetector $suspend = new SuspendDetector(),
    ) {
    }

    /**
     * After the machine slept every heartbeat is old, so the crawls get until the next sweep to write one.
     *
     * @return list<array{run_id: int, shop: string, phase: string, close_reason: string}>
     */
    public function sweep(): array
    {
        return $this->suspend->hasSlept() ? [] : $this->repository->sweep();
    }

    public function sweepOrphanedProcessingItems(): int
    {
        return $this->repository->sweepOrphanedProcessingItems();
    }
}
