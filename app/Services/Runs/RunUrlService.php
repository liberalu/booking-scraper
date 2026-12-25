<?php

declare(strict_types=1);

namespace App\Services\Runs;

use App\DTO\ReadModel\Page;
use App\DTO\ReadModel\RunUrlList;
use App\DTO\Request\RunQueryInput;
use App\Models\ScrapeRun;
use App\Repositories\RunUrlReadRepository;
use App\Runs\RunPhase;
use App\Runs\UrlItemStatus;
use App\Support\SortDirection;

final readonly class RunUrlService
{
    private const string ALL_STATUSES = 'all';
    private const string DEFAULT_SORT = 'started';
    private const int DEFAULT_PER_PAGE = 50;
    private const int MAX_PER_PAGE = 200;

    public function __construct(
        private RunUrlReadRepository $urls,
    ) {
    }

    public function index(RunQueryInput $input, ScrapeRun $run): RunUrlList
    {
        $page = max(1, $input->page ?? 1);
        $perPage = max(1, min($input->perPage ?? self::DEFAULT_PER_PAGE, self::MAX_PER_PAGE));
        $sort = $input->sort ?? self::DEFAULT_SORT;
        $order = SortDirection::fromInput($input->order);
        $breakdown = $this->urls->breakdown($run);
        $isLive = array_sum($breakdown) > 0;
        $status = $isLive ? UrlItemStatus::tryFrom($input->status ?? '') : null;

        return new RunUrlList(
            isLive: $isLive,
            breakdown: $breakdown,
            status: $status->value ?? self::ALL_STATUSES,
            sort: $sort,
            order: $order->value,
            urls: match (true) {
                $isLive => $this->urls->workList($run, $input, $status, $sort, $order, $page, $perPage),
                str_starts_with($run->phase, RunPhase::Discover->value) => $this->urls->lastSeenBy($run, $page, $perPage),
                default => new Page([], 0, $page, $perPage),
            },
        );
    }
}
