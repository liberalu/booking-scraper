<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\LifecycleState;
use App\Enums\RunStatus;
use App\Enums\UrlItemStatus;
use App\Support\FailureReason;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final readonly class ReaperRepository
{
    public const int DEAD_RUN_SECONDS = 60;
    public const int STUCK_ROW_THRESHOLD_S = 120;
    public const int PAUSED_RUN_SECONDS = 604800;
    public const int RESUMABLE_RETENTION_SECONDS = 604800;

    public function __construct(
        private RunFinisherRepository $finisher = new RunFinisherRepository(),
    ) {
    }

    /**
     * @return list<array{run_id: int, shop: string, phase: string, close_reason: string}>
     */
    public function sweep(): array
    {
        $now = Date::now('UTC');

        $candidates = DB::table('scrape_runs')
            ->join('shops', 'shops.id', '=', 'scrape_runs.shop_id')
            ->whereIn('scrape_runs.status', RunStatus::ACTIVE)
            ->get([
                'scrape_runs.id',
                'scrape_runs.status',
                'scrape_runs.last_heartbeat',
                'scrape_runs.started_at',
                'scrape_runs.phase',
                'shops.name as shop',
            ]);

        $killed = [];
        foreach ($candidates as $raw) {
            $run = DatabaseRow::from($raw);
            $lastActivity = $run->nullableString('last_heartbeat') ?? $run->nullableString('started_at');
            $status = $run->string('status');
            $timeout = $status === RunStatus::Paused->value
                ? self::PAUSED_RUN_SECONDS
                : self::DEAD_RUN_SECONDS;
            if ($lastActivity === null
                || Date::parse($lastActivity)->gte($now->copy()->subSeconds($timeout))) {
                continue;
            }

            $reason = match ($status) {
                RunStatus::Paused->value => 'paused_timeout',
                RunStatus::Stopping->value => 'stop_timeout',
                default => 'heartbeat_timeout',
            };

            $this->finisher->finish($run->int('id'), RunStatus::Failed->value, $reason);
            $killed[] = [
                'run_id' => $run->int('id'),
                'shop' => $run->string('shop'),
                'phase' => $run->string('phase'),
                'close_reason' => $reason,
            ];
        }

        $this->sweepOrphanedProcessingItems();
        $this->expireResumableFailures();

        return $killed;
    }

    public function expireResumableFailures(): int
    {
        return DB::table('scrape_runs')
            ->where('status', RunStatus::Failed->value)
            ->where('resumable_after_failure', true)
            ->where('finished_at', '<', Date::now('UTC')->subSeconds(
                self::RESUMABLE_RETENTION_SECONDS,
            ))
            ->update([
                'resumable_after_failure' => false,
            ]);
    }

    public function sweepOrphanedProcessingItems(): int
    {

        $terminalRuns = DB::table('scrape_runs')
            ->whereNotIn('status', RunStatus::WORKING)
            ->whereExists(function (Builder $query): void {
                $query->from('scrape_url_items')
                    ->whereColumn('scrape_url_items.run_id', 'scrape_runs.id')
                    ->where('scrape_url_items.status', UrlItemStatus::Processing->value)
                    ->whereNull('scrape_url_items.done_at');
            })
            ->pluck('id');

        $swept = 0;
        foreach ($terminalRuns as $runId) {
            $swept += $this->finisher->abortProcessingItems(
                DatabaseRow::from([
                    'id' => $runId,
                ])->int('id'),
            );
        }

        return $swept + $this->failStuckRows();
    }

    private function failStuckRows(): int
    {
        $cutoff = Date::now('UTC')->subSeconds(self::STUCK_ROW_THRESHOLD_S);

        $items = DB::table('scrape_url_items')
            ->join('scrape_runs', 'scrape_runs.id', '=', 'scrape_url_items.run_id')
            ->whereIn('scrape_runs.status', RunStatus::WORKING)
            ->where('scrape_url_items.status', UrlItemStatus::Processing->value)
            ->whereNull('scrape_url_items.done_at')
            ->whereNotNull('scrape_url_items.claimed_at')
            ->where('scrape_url_items.claimed_at', '<', $cutoff)
            ->get([
                'scrape_url_items.id',
                'scrape_url_items.run_id',
                'scrape_url_items.shop_id',
                'scrape_url_items.url',
                'scrape_url_items.discovered_url_id',
            ]);

        $now = Date::now('UTC');
        DB::table('scrape_url_items')
            ->whereIn('id', $items->pluck('id')->all())
            ->update([
                'status' => UrlItemStatus::Failed->value,
                'done_at' => $now,
            ]);
        DB::table('scrape_failures')->insert($items->map(
            static fn ($item): array => [
                'scrape_url_item_id' => $item->id,
                'run_id' => $item->run_id,
                'shop_id' => $item->shop_id,
                'url' => $item->url,
                'discovered_url_id' => $item->discovered_url_id,
                'occurred_at' => $now,
                'error_reason' => FailureReason::STUCK_IN_PROCESSING,
                'http_status' => null,
                'error_detail' => FailureReason::STUCK_IN_PROCESSING,
                'lifecycle_state' => LifecycleState::New->value,
            ],
        )->all());

        return $items->count();
    }
}
