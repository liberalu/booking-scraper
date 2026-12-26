<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\RunStatus;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Queue rows of finished runs: kept for the dashboard's history, nothing crawls from them.
 */
final class QueueHistoryRepository
{
    private const int DELETE_BATCH_SIZE = 10000;

    /**
     * @return list<int>
     */
    public function finishedRunIds(DateTimeInterface $before): array
    {
        $ids = [];
        foreach (DB::table('scrape_runs')
            ->whereIn('status', RunStatus::FINISHED)
            ->whereRaw('coalesce(finished_at, started_at) < ?', [$before])
            ->whereExists(function (Builder $query): void {
                $query->select(DB::raw(1))
                    ->from('scrape_url_items')
                    ->whereColumn('scrape_url_items.run_id', 'scrape_runs.id');
            })
            ->orderBy('id')
            ->get(['id']) as $row) {
            $ids[] = DatabaseRow::from($row)->int('id');
        }

        return $ids;
    }

    /**
     * @param list<int> $runIds
     */
    public function queueRowCount(array $runIds): int
    {
        return DB::table('scrape_url_items')->whereIn('run_id', $runIds)->count();
    }

    /**
     * Failures that go with the queue rows: the foreign key cascades.
     *
     * @param  list<int>  $runIds
     */
    public function failureCount(array $runIds): int
    {
        return DB::table('scrape_failures')
            ->join('scrape_url_items', 'scrape_url_items.id', '=', 'scrape_failures.scrape_url_item_id')
            ->whereIn('scrape_url_items.run_id', $runIds)
            ->count();
    }

    /**
     * In batches, so a crawl writing to the same table never waits behind one long delete.
     */
    public function deleteQueueRows(int $runId): int
    {
        $deleted = 0;
        do {
            $batch = DB::table('scrape_url_items')
                ->whereIn('id', DB::table('scrape_url_items')
                    ->select('id')
                    ->where('run_id', $runId)
                    ->limit(self::DELETE_BATCH_SIZE))
                ->delete();
            $deleted += $batch;
        } while ($batch === self::DELETE_BATCH_SIZE);

        return $deleted;
    }
}
