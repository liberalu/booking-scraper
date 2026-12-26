<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\LifecycleState;
use App\Enums\RunEvent;
use App\Enums\RunStatus;
use App\Enums\UrlItemStatus;
use App\Models\ValidationIssue;
use App\Support\FailureReason;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final readonly class RunFinisherRepository
{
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
            $wasNonTerminal = in_array($row->string('status'), RunStatus::ACTIVE, true);

            // The reaper can give up on a crawl that is still working; its own word at the end wins.
            $overrulesFailure = $status === RunStatus::Completed->value
                && $row->string('status') === RunStatus::Failed->value;

            $fields = [
                'status' => $status,
                'finished_at' => Date::now('UTC'),
            ];

            if ($overrulesFailure || ($reason !== null && $row->nullableString('close_reason') === null)) {
                $fields['close_reason'] = $reason;
            }
            if ($resumableAfterFailure) {
                $fields['resumable_after_failure'] = true;
            }
            DB::table('scrape_runs')->where('id', $runId)->update($fields);

            if (!$wasNonTerminal && !$overrulesFailure) {
                return true;
            }

            $this->abortProcessingItems($runId);
            if ($status === RunStatus::Completed->value) {
                $this->resolveMechanicsFailures($runId);
                $this->resolveFailureIssue($runId);
            }
            if ($status === RunStatus::Failed->value) {
                $this->recordFailureIssue($runId, $row->int('shop_id'), $reason ?? 'finished_failed');
            }
            if (in_array($status, RunStatus::FINISHED, true)) {
                $fresh = DatabaseRow::from(DB::table('scrape_runs')->where('id', $runId)->first());
                $this->failsafe->recordEvent(
                    $runId,
                    $status === RunStatus::Completed->value ? RunEvent::Completed : RunEvent::Failed,
                    [
                        'close_reason' => $fresh->nullableString('close_reason'),
                        'urls_processed' => $fresh->int('urls_processed'),
                        'error_count' => $fresh->int('error_count'),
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
            ->where('status', UrlItemStatus::Processing->value)
            ->whereNull('done_at')
            ->get(['id', 'run_id', 'shop_id', 'url', 'discovered_url_id']);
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
                'error_reason' => FailureReason::RUN_ABORTED,
                'http_status' => null,
                'error_detail' => FailureReason::RUN_ABORTED,
                'lifecycle_state' => LifecycleState::New->value,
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
            ->where('lifecycle_state', LifecycleState::New->value)
            ->update([
                'lifecycle_state' => LifecycleState::Resolved->value,
            ]);
    }

    private function resolveFailureIssue(int $runId): void
    {
        DB::table('validation_issues')
            ->where('last_seen_run_id', $runId)
            ->where('issue', ValidationIssue::ISSUE_SCRAPE_RUN_FAILED)
            ->where('lifecycle_state', LifecycleState::New->value)
            ->update([
                'lifecycle_state' => LifecycleState::Resolved->value,
                'resolved_at' => Date::now('UTC'),
            ]);
    }

    private function recordFailureIssue(int $runId, int $shopId, string $reason): void
    {
        $existing = DB::table('validation_issues')
            ->where('last_seen_run_id', $runId)
            ->where('issue', ValidationIssue::ISSUE_SCRAPE_RUN_FAILED)
            ->exists();
        if ($existing) {
            return;
        }
        DB::table('validation_issues')->insert([
            'last_seen_run_id' => $runId,
            'shop_id' => $shopId,
            'url' => "run:{$runId}",
            'field' => 'run',
            'issue' => ValidationIssue::ISSUE_SCRAPE_RUN_FAILED,
            'raw_value' => $reason,
            'lifecycle_state' => LifecycleState::New->value,
            'run_count' => 1,
        ]);
    }
}
