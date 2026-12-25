<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\DTO\Request\RunQueryInput;
use App\Models\ScrapeRun;
use App\Services\Runs\RunUrlService;

final readonly class RunUrlsQuery
{
    public function __construct(
        private RunUrlService $urls,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(RunQueryInput $input, ScrapeRun $run): array
    {
        return $this->urls->index($input, $run)->toArray();
    }
}
