<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Issues\LifecycleState;

final readonly class IssueStateCounts
{
    public function __construct(
        public int $new,
        public int $acknowledged,
        public int $snoozed,
        public int $resolved,
    ) {
    }

    public function total(): int
    {
        return $this->new + $this->acknowledged + $this->snoozed + $this->resolved;
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return [
            LifecycleState::New->value => $this->new,
            LifecycleState::Acknowledged->value => $this->acknowledged,
            LifecycleState::Snoozed->value => $this->snoozed,
            LifecycleState::Resolved->value => $this->resolved,
        ];
    }
}
