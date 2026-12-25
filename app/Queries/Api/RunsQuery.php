<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\DTO\Request\RunQueryInput;
use App\Models\ScrapeRun;
use App\Services\Runs\RunDetailService;
use App\Services\Runs\RunListService;

final readonly class RunsQuery
{
    public function __construct(
        private RunListService $list,
        private RunDetailService $details,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function index(RunQueryInput $input): array
    {
        return $this->list->index($input)->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(ScrapeRun $run): array
    {
        return $this->details->show($run)->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function books(RunQueryInput $input, ScrapeRun $run): array
    {
        return $this->details->books($input, $run)->toArray();
    }
}
