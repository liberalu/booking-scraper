<?php

declare(strict_types=1);

namespace App\Services\Runs;

use App\DTO\ReadModel\RetryReservation;
use App\DTO\ReadModel\RunStateSnapshot;
use App\DTO\Request\RunMutationInput;
use App\Enums\RunActor;
use App\Enums\RunEvent;
use App\Enums\RunPhase;
use App\Enums\RunStatus;
use App\Exceptions\ActionFailed;
use App\Models\ScrapeRun;
use App\Repositories\RunFailsafeRepository;
use App\Repositories\RunReconcilerRepository;
use App\Repositories\RunSpawnRepository;

/**
 * Which runs an operator may take up again, and what is written to one before its crawl is launched.
 *
 * The rules are checked again under the lock: the run may have changed since the caller checked them.
 */
final readonly class RunReservationService
{
    public function __construct(
        private RunSpawnRepository $runs,
        private RunFailsafeRepository $events,
        private RunReconcilerRepository $reconciler,
    ) {
    }

    /**
     * @return ?int the run the new crawl should adopt, null when it starts afresh
     */
    public function reserveRerun(ScrapeRun $run): ?int
    {
        return $this->runs->locked($run, function (ScrapeRun $locked): ?int {
            $isResumable = $locked->status === RunStatus::Failed->value
                && $locked->phase === RunPhase::Scan->value
                && $this->runs->pendingCount($locked) > 0;
            if ($isResumable) {
                $this->runs->markResumable($locked);
            }
            $this->record($locked, RunEvent::Rerun, [
                'previous_status' => $locked->status,
            ]);

            return $isResumable ? $locked->id : null;
        });
    }

    /**
     * @return int how many URLs are left to continue with
     */
    public function checkContinuable(ScrapeRun $run): int
    {
        if ($run->status !== RunStatus::Failed->value) {
            throw ActionFailed::badRequest([
                'detail' => "Only failed runs can be continued; status='{$run->status}'",
            ]);
        }
        $pending = $this->runs->pendingCount($run);
        if ($pending === 0) {
            throw ActionFailed::badRequest([
                'detail' => 'Nothing left to continue: no pending URLs on this run.',
            ]);
        }

        return $pending;
    }

    /**
     * @return RunStateSnapshot what to put back if the crawl cannot be launched
     */
    public function reserveContinue(ScrapeRun $run): RunStateSnapshot
    {
        return $this->runs->locked($run, function (ScrapeRun $locked): RunStateSnapshot {
            $pending = $this->checkContinuable($locked);
            $this->runs->reopen($locked);
            $this->reconciler->resetRetryableFailures($locked->id);
            $this->record($locked, RunEvent::Continued, [
                'pending_count' => $pending,
            ]);

            return RunStateSnapshot::of($locked);
        });
    }

    public function checkRetryable(RunMutationInput $input, ScrapeRun $run): void
    {
        if ($run->phase !== RunPhase::Scan->value) {
            throw ActionFailed::badRequest([
                'detail' => "Retry is only supported for scan runs; phase='{$run->phase}'",
            ]);
        }
        if (!$this->runs->hasRetryCandidates($input, $run)) {
            throw ActionFailed::badRequest([
                'detail' => 'No matching failed URLs to retry.',
            ]);
        }
    }

    public function reserveRetry(RunMutationInput $input, ScrapeRun $run): RetryReservation
    {
        return $this->runs->locked($run, function (ScrapeRun $locked) use ($input): RetryReservation {
            $this->checkRetryable($input, $locked);
            $requeued = $this->runs->requeueFailed($input, $locked);
            $this->record($locked, RunEvent::RetryFailures, [
                ...$this->appliedFilters($input),
                'rows_reset' => $requeued,
            ]);
            $isFinished = in_array($locked->status, RunStatus::FINISHED, true);
            if ($isFinished) {
                $this->runs->reopen($locked);
            }

            return new RetryReservation(
                $requeued,
                $locked->status,
                $isFinished ? RunStateSnapshot::of($locked) : null,
            );
        });
    }

    /**
     * @param array<string, int|string|null> $payload
     */
    private function record(ScrapeRun $run, RunEvent $event, array $payload): void
    {
        $this->events->recordEvent($run->id, $event, $payload, RunActor::Operator);
    }

    /**
     * @return array<string, int|string|null>
     */
    private function appliedFilters(RunMutationInput $input): array
    {
        $filters = [];
        if ($input->errorReasonIsNull) {
            $filters['error_reason_filter'] = null;
        } elseif ($input->errorReason !== '') {
            $filters['error_reason_filter'] = $input->errorReason;
        }
        if ($input->httpStatusIsNull) {
            $filters['http_status_filter'] = null;
        } elseif ($input->httpStatus !== null) {
            $filters['http_status_filter'] = $input->httpStatus;
        }

        return $filters;
    }
}
