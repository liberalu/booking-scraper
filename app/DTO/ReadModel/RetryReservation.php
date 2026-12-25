<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class RetryReservation
{
    /**
     * @param int               $matches  URLs put back in the queue
     * @param ?RunStateSnapshot $previous what the run was before it was reopened; null when it is still going and picks them up itself
     */
    public function __construct(
        public int $matches,
        public string $status,
        public ?RunStateSnapshot $previous,
    ) {
    }
}
