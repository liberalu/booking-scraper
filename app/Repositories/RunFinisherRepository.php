<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Runs\FailureReason;
use App\Runs\RunEvent;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final readonly class RunFinisherRepository
{
    private const array NON_TERMINAL = ['running', 'stopping', 'paused'];

    public function __construct(
        private RunFailsafeRepository $failsafe = new RunFailsafeRepository(),
    ) {
    }

    public function finish(
        int $runId,
        string $status,
        ?string $reason = null,
        bool $resumableAfterFailure = false,
    ): bool {
        return DB::transaction(function () use (
            $runId,
            $status,
            $reason,
            $resumableAfterFailure
        ): bool {
            $run = DB::table('scrape_runs')->where('id', $runId)->lockForUpdate()->first();
            if ($run === null) {
                return false;
            }

            $row = DatabaseRow::from($run);
            $wasNonTerminal = in_array($row->string('status'), self::NON_TERMINAL, true);

            $fields = [
                'status' => $status,
                'finished_at' => Date::now('UTC'),
            ];

            if ($reason !== null && $row->nullableString('close_reason') === null) {
                $fields['close_reason'] = $reason;
            }
            if ($resumableAfterFailure) {
                $fields['resumable_after_failure'] = true;
            }
            DB::table('scrape_runs')->where('id', $runId)->update($fields);

            if (!$wasNonTerminal) {
                return true;
            }

            $this->abortProcessingItems($runId);
            if ($status === 'completed') {
                $this->resolveMechanicsFailures($runId);
            }
            if ($status === 'failed') {
                $this->recordFailureIssue($runId, $row->int('shop_id'), $reason ?? 'finished_failed');
            }
            if (in_array($status, ['completed', 'failed'], true)) {
                $fresh = DB::table('scrape_runs')->where('id', $runId)->first();
                $freshRow = DatabaseRow::nullable($fresh);
                $this->failsafe->recordEvent(
                    $runId,
                    $status === 'completed' ? RunEvent::COMPLETED : RunEvent::FAILED,
                    [
                        'close_reason' => $freshRow?->nullableString('close_reason'),
                        'urls_processed' => $freshRow?->nullableInt('urls_processed') ?? 0,
                        'error_count' => $freshRow?->nullableInt('error_count') ?? 0,
                    ],
                );
            }

            return true;
        });
    }

    public function abortProcessingItems(int $runId): int
    {
        $items = DB::table('scrape_url_items')
            ->where('run_id', $runId)
            ->where('status', 'processing')
            ->whereNull('done_at')
            ->get(['id', 'run_id', 'shop_id', 'url', 'discovered_url_id']);
        if ($items->isEmpty()) {
            return 0;
        }

        $now = Date::now('UTC');
        DB::table('scrape_url_items')
            ->whereIn('id', $items->pluck('id')->all())
            ->update([
                'status' => 'failed',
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
                'error_reason' => FailureReason::RUN_ABORTED,
                'http_status' => null,
                'error_detail' => FailureReason::RUN_ABORTED,
                'lifecycle_state' => 'new',
            ],
        )->all());

        return $items->count();
    }

    /**
     * run_aborted / stuck_in_processing describe how the run stopped, and the
     * replacement process re-queued them; once it completes they are history.
     * URL-level failures (http_*) stay until the URL itself is decided.
     */
    private function resolveMechanicsFailures(int $runId): void
    {
        DB::table('scrape_failures')
            ->where('run_id', $runId)
            ->whereIn('error_reason', [FailureReason::RUN_ABORTED, FailureReason::STUCK_IN_PROCESSING])
            ->where('lifecycle_state', 'new')
            ->update([
                'lifecycle_state' => 'resolved',
            ]);
    }

    private function recordFailureIssue(int $runId, int $shopId, string $reason): void
    {
        $existing = DB::table('validation_issues')
            ->where('last_seen_run_id', $runId)
            ->where('issue', 'scrape_run_failed')
            ->exists();
        if ($existing) {
            return;
        }
        DB::table('validation_issues')->insert([
            'last_seen_run_id' => $runId,
            'shop_id' => $shopId,
            'url' => "run:{$runId}",
            'field' => 'run',
            'issue' => 'scrape_run_failed',
            'raw_value' => $reason,
            'lifecycle_state' => 'new',
            'run_count' => 1,
        ]);
    }
}
