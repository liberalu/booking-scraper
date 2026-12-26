<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\RunStatus;
use App\Enums\UrlItemStatus;
use App\Support\FailureReason;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class RunReconcilerRepository
{
    public const int RETRY_CAP = 3;
    private const array RETRYABLE_REASONS = [
        FailureReason::RUN_ABORTED,
        FailureReason::STUCK_IN_PROCESSING,
        FailureReason::SUBDIVISION_5XX,
    ];

    public function __construct(
        private RunFinisherRepository $finisher = new RunFinisherRepository(),
    ) {
    }

    /**
     * @return list<array{id: int, shop: string, phase: string}>
     */
    public function markOrphansFailed(): array
    {
        $orphans = DB::table('scrape_runs')
            ->join('shops', 'shops.id', '=', 'scrape_runs.shop_id')
            ->where('scrape_runs.status', RunStatus::Running->value)
            ->select('scrape_runs.id', 'shops.name as shop', 'scrape_runs.phase')
            ->get();

        if ($orphans->isEmpty()) {
            return [];
        }

        $result = [];
        foreach ($orphans as $orphan) {
            $row = DatabaseRow::from($orphan);
            $this->finisher->finish(
                $row->int('id'),
                RunStatus::Failed->value,
                'orphan_on_boot',
                resumableAfterFailure: true,
            );
            $result[] = [
                'id' => $row->int('id'),
                'shop' => $row->string('shop'),
                'phase' => $row->string('phase'),
            ];
        }

        return $result;
    }

    public function resetRetryableFailures(int $runId, int $cap = self::RETRY_CAP, bool $retryRateLimited = false): int
    {
        $ids = DB::table('scrape_url_items')
            ->join(
                'scrape_failures',
                'scrape_failures.scrape_url_item_id',
                '=',
                'scrape_url_items.id',
            )
            ->where('scrape_url_items.run_id', $runId)
            ->where('scrape_url_items.status', UrlItemStatus::Failed->value)
            ->where('scrape_url_items.attempts', '<', $cap)
            ->where('scrape_failures.run_id', $runId)
            ->where(static function (Builder $query) use ($retryRateLimited): void {
                $query->whereIn('scrape_failures.error_reason', self::RETRYABLE_REASONS);
                if ($retryRateLimited) {
                    $query->orWhere('scrape_failures.http_status', 429);
                }
            })
            ->distinct()
            ->pluck('scrape_url_items.id')
            ->all();

        if ($ids === []) {
            return 0;
        }

        return DB::table('scrape_url_items')
            ->whereIn('id', $ids)
            ->update([
                'status' => UrlItemStatus::Pending->value,
                'done_at' => null,
            ]);
    }

    public function releaseStuckProcessing(int $runId): int
    {
        return DB::table('scrape_url_items')
            ->where('run_id', $runId)
            ->where('status', UrlItemStatus::Processing->value)
            ->update([
                'status' => UrlItemStatus::Pending->value,
                'claimed_at' => null,
            ]);
    }
}
