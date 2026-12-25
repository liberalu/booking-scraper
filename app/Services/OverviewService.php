<?php

declare(strict_types=1);

namespace App\Services;

use App\DTO\ReadModel\Overview;
use App\Repositories\DashboardStatisticsRepository;
use App\Services\Runs\RunSummaryService;
use App\Services\Shops\ShopReadService;

final readonly class OverviewService
{
    private const array REPORTED_FIELDS = ['author', 'isbn', 'publisher', 'year', 'format'];
    private const int RECENT_RUNS = 10;
    private const int ACTIVITY_DAYS = 14;

    public function __construct(
        private DashboardStatisticsRepository $statistics,
        private RunSummaryService $runs,
        private ShopReadService $shops,
    ) {
    }

    public function show(): Overview
    {
        return new Overview(
            totals: $this->statistics->catalogueTotals(),
            completeness: $this->statistics->completeness(self::REPORTED_FIELDS),
            recentRuns: $this->runs->summarize($this->statistics->recentRuns(self::RECENT_RUNS)),
            openIssues: $this->statistics->newIssuesByType(),
            shops: $this->shops->index(),
            activity: $this->statistics->scrapeActivityByDay(self::ACTIVITY_DAYS),
        );
    }
}
