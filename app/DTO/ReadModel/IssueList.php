<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Issues\IssueKind;

final readonly class IssueList
{
    private const string ALL_KINDS = 'all';

    /**
     * @param Page<ListedIssue> $issues
     * @param IssueStateCounts  $counts under the same filter, whatever the state
     */
    public function __construct(
        public Page $issues,
        public IssueStateCounts $counts,
        public ?IssueKind $kind,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'issues' => array_map(static fn (ListedIssue $issue): array => $issue->toArray(), $this->issues->items),
            ...$this->issues->meta(),
            'counts' => [
                ...$this->counts->toArray(),
                'total' => $this->counts->total(),
            ],
            'kind' => $this->kind->value ?? self::ALL_KINDS,
        ];
    }
}
