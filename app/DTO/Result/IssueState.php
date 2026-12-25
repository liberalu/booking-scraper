<?php

declare(strict_types=1);

namespace App\DTO\Result;

final readonly class IssueState
{
    public function __construct(
        public int $id,
        public string $state,
    ) {
    }

    /**
     * @return array{id: int, lifecycle_state: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'lifecycle_state' => $this->state,
        ];
    }
}
