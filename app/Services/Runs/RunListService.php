<?php

declare(strict_types=1);

namespace App\Services\Runs;

use App\DTO\ReadModel\Page;
use App\DTO\ReadModel\RunList;
use App\DTO\Request\RunQueryInput;
use App\Models\ScrapeRun;
use App\Repositories\RunListReadRepository;
use Illuminate\Support\Facades\Date;

final readonly class RunListService
{
    private const int DEFAULT_PER_PAGE = 30;
    private const int MAX_PER_PAGE = 200;
    private const int KPI_WINDOW_HOURS = 24;

    public function __construct(
        private RunListReadRepository $runs,
        private RunSummaryService $summaries,
    ) {
    }

    public function index(RunQueryInput $input): RunList
    {
        $page = $this->runs->page(
            $input,
            page: max(1, $input->page ?? 1),
            perPage: max(1, min($input->perPage ?? self::DEFAULT_PER_PAGE, self::MAX_PER_PAGE)),
        );
        $runIds = array_map(static fn (ScrapeRun $run): int => $run->id, $page->items);
        $runs = $this->summaries->summarize(
            $page->items,
            $this->runs->itemCounts($runIds),
            $this->runs->validationIssueCounts($runIds),
        );

        return new RunList(
            new Page($runs, $page->total, $page->page, $page->perPage),
            $this->runs->kpis(Date::now('UTC')->subHours(self::KPI_WINDOW_HOURS)),
        );
    }
}
