<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class RunIssueCount
{
    public function __construct(
        public string $field,
        public string $issue,
        public int $count,
    ) {
    }

    /**
     * @return array{field: string, issue: string, count: int}
     */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'issue' => $this->issue,
            'count' => $this->count,
        ];
    }
}
