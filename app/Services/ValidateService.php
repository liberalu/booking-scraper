<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ValidationRepository;

final readonly class ValidateService
{
    public function __construct(
        private ValidationRepository $validation,
        private ValidationChecks $checks,
    ) {
    }

    /**
     * @return array<string, int> how many findings of each type
     */
    public function run(int $shopId, int $runId): array
    {
        // First, so that a book this delists cannot fire findings.
        $this->validation->deactivateNonProducts($shopId);

        $findings = $this->checks->all($shopId);
        $this->validation->persist($findings, $shopId, $runId);

        $counters = [];
        foreach ($findings as $finding) {
            $counters[$finding->type->value] = ($counters[$finding->type->value] ?? 0) + 1;
        }
        ksort($counters);

        return $counters;
    }
}
