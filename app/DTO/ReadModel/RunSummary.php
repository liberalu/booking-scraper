<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\ScrapeRun;
use App\Support\RunPresenter;

final readonly class RunSummary
{
    /**
     * @param ?RunItemCounts $items null shows the counters kept on the run itself
     */
    public function __construct(
        public ScrapeRun $run,
        public ?int $terminalCount,
        public bool $isRescrape,
        public ?RunItemCounts $items = null,
        public int $validationIssues = 0,
    ) {
    }

    /**
     * @return array<string, bool|float|int|string|null>
     */
    public function toArray(): array
    {
        return RunPresenter::toArray(
            $this->run,
            terminalCount: $this->terminalCount,
            validationIssues: $this->validationIssues,
            itemsAdded: $this->items?->added,
            itemsUpdated: $this->items?->updated,
            rescrape: $this->isRescrape,
        );
    }
}
