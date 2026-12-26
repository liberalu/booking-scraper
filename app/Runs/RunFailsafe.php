<?php

declare(strict_types=1);

namespace App\Runs;

use App\Enums\RunActor;
use App\Enums\RunEvent;
use App\Repositories\RunFailsafeRepository;

final readonly class RunFailsafe
{
    public function __construct(
        private RunFailsafeRepository $repository = new RunFailsafeRepository(),
    ) {
    }

    public function finalize(
        int $runId,
        string $status,
        string $reason,
        bool $resumableAfterFailure = false,
        ?string $dsn = null,
    ): bool {
        return $this->repository->finalize(
            $runId,
            $status,
            $reason,
            $resumableAfterFailure,
            $dsn,
        );
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    public function recordEvent(
        int $runId,
        RunEvent $event,
        ?array $payload = null,
        RunActor $actor = RunActor::System,
    ): void {
        $this->repository->recordEvent($runId, $event, $payload, $actor);
    }
}
