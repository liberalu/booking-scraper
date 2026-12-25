<?php

declare(strict_types=1);

namespace App\Services\Runs;

use App\DTO\ReadModel\RunItemCounts;
use App\DTO\ReadModel\RunSummary;
use App\Models\ScrapeRun;
use App\Repositories\DashboardStatisticsRepository;

/**
 * Adds to runs what the dashboard shows beside them and the run row does not store.
 */
final readonly class RunSummaryService
{
    public function __construct(
        private DashboardStatisticsRepository $statistics,
    ) {
    }

    /**
     * @param  list<ScrapeRun>  $runs
     * @param  array<int, RunItemCounts>  $items  by run id
     * @param  array<int, int>  $validationIssues  by run id
     * @return list<RunSummary>
     */
    public function summarize(array $runs, array $items = [], array $validationIssues = []): array
    {
        $runIds = array_map(static fn (ScrapeRun $run): int => $run->id, $runs);
        $terminal = $this->statistics->runTerminalCounts($runIds);
        $rescrape = $this->statistics->rescrapeFlags($runIds);

        return array_map(static fn (ScrapeRun $run): RunSummary => new RunSummary(
            run: $run,
            terminalCount: $terminal[$run->id] ?? null,
            isRescrape: isset($rescrape[$run->id]),
            items: $items[$run->id] ?? null,
            validationIssues: $validationIssues[$run->id] ?? 0,
        ), $runs);
    }
}
