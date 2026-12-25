<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\ScrapeRunEvent;
use App\Support\RunPresenter;

final readonly class RunDetail
{
    /**
     * @param list<RunIssueCount>  $issues
     * @param list<ScrapeRunEvent> $events
     */
    public function __construct(
        public RunSummary $summary,
        public array $issues,
        public ?string $closeReason,
        public int $pendingCount,
        public array $events,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...$this->summary->toArray(),
            'issues' => array_map(static fn (RunIssueCount $issue): array => $issue->toArray(), $this->issues),
            'close_reason' => $this->closeReason,
            'pending_count' => $this->pendingCount,
            'events' => array_map(RunPresenter::event(...), $this->events),
        ];
    }
}
