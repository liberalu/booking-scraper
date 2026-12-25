<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class Overview
{
    private const int TOP_ISSUE_TYPES = 6;

    /**
     * @param list<FieldCompleteness> $completeness
     * @param list<RunSummary>        $recentRuns
     * @param list<IssueTypeCount>    $openIssues   most frequent first
     * @param list<ShopSummary>       $shops
     * @param list<int>               $activity     scraped items per day, oldest first
     */
    public function __construct(
        public CatalogueTotals $totals,
        public array $completeness,
        public array $recentRuns,
        public array $openIssues,
        public array $shops,
        public array $activity,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'stats' => [
                ...$this->totals->toArray(),
                'open_issues' => array_sum(array_map(static fn (IssueTypeCount $type): int => $type->count, $this->openIssues)),
            ],
            'completeness' => $this->totals->shopBooks === 0 ? [] : array_map(static fn (FieldCompleteness $field): array => [
                'field' => $field->field,
                'pct' => $field->percent(),
            ], $this->completeness),
            'recent_runs' => array_map(static fn (RunSummary $run): array => $run->toArray(), $this->recentRuns),
            'issue_clusters' => array_map(
                static fn (IssueTypeCount $type): array => $type->toArray(),
                array_slice($this->openIssues, 0, self::TOP_ISSUE_TYPES),
            ),
            'shops' => array_map(static fn (ShopSummary $shop): array => $shop->toCard(), $this->shops),
            'activity' => $this->activity,
        ];
    }
}
