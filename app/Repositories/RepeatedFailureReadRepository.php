<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\RunStatus;
use App\Models\ScrapeRun;
use App\Models\ValidationIssue;

final class RepeatedFailureReadRepository
{
    /**
     * One run per shop and phase that ever finished, carrying only those two fields.
     *
     * @return list<ScrapeRun>
     */
    public function finishedPhases(): array
    {
        return array_values(ScrapeRun::query()
            ->select('shop_id', 'phase')
            ->whereIn('status', RunStatus::FINISHED)
            ->groupBy('shop_id', 'phase')
            ->get()
            ->all());
    }

    /**
     * @return list<ScrapeRun>
     */
    public function lastFinished(int $shopId, string $phase, int $limit): array
    {
        return array_values(ScrapeRun::with('shop')
            ->where('shop_id', $shopId)
            ->where('phase', $phase)
            ->whereIn('status', RunStatus::FINISHED)
            ->orderByRaw('finished_at desc nulls last')
            ->limit($limit)
            ->get()
            ->all());
    }

    /**
     * @param  list<int>  $runIds
     * @return list<string>
     */
    public function failureReasons(array $runIds): array
    {
        $reasons = [];
        foreach (ValidationIssue::whereIn('last_seen_run_id', $runIds)
            ->where('issue', ValidationIssue::ISSUE_SCRAPE_RUN_FAILED)
            ->whereNotNull('raw_value')
            ->get() as $issue) {
            $reasons[$issue->last_seen_run_id] = (string) $issue->raw_value;
        }

        return array_values(array_unique($reasons));
    }
}
