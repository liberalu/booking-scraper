<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Support\IssueMetadata;

final readonly class IssueTypeCount
{
    public function __construct(
        public string $issueType,
        public int $count,
    ) {
    }

    /**
     * @return array{issue_type: string, count: int, severity: string}
     */
    public function toArray(): array
    {
        return [
            'issue_type' => $this->issueType,
            'count' => $this->count,
            'severity' => IssueMetadata::severity($this->issueType),
        ];
    }
}
