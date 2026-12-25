<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\Services\OverviewService;

final readonly class OverviewQuery
{
    public function __construct(
        private OverviewService $overview,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        return $this->overview->show()->toArray();
    }
}
