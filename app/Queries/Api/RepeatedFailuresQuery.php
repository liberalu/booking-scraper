<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\DTO\ReadModel\RepeatedFailure;
use App\Services\Runs\RepeatedFailureService;

final readonly class RepeatedFailuresQuery
{
    public function __construct(
        private RepeatedFailureService $failures,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        return [
            'items' => array_map(
                static fn (RepeatedFailure $failure): array => $failure->toArray(),
                $this->failures->index(),
            ),
        ];
    }
}
