<?php

declare(strict_types=1);

namespace App\Services\Runs;

use App\DTO\ReadModel\RunBookPage;
use App\DTO\ReadModel\RunDetail;
use App\DTO\Request\RunQueryInput;
use App\Exceptions\ActionFailed;
use App\Models\ScrapeRun;
use App\Repositories\RunDetailReadRepository;
use App\Runs\RunBookChange;
use App\Runs\RunStatus;

final readonly class RunDetailService
{
    private const string COMPLETED_OK = 'completed_ok';
    private const string COMPLETED_WITH_ERRORS = 'completed_with_errors';
    private const string FAILED_WITHOUT_REASON = 'failed';
    private const int DEFAULT_PER_PAGE = 50;
    private const int MAX_PER_PAGE = 100;

    public function __construct(
        private RunDetailReadRepository $runs,
        private RunSummaryService $summaries,
    ) {
    }

    public function show(ScrapeRun $run): RunDetail
    {
        return new RunDetail(
            summary: $this->summaries->summarize([$run], [
                $run->id => $this->runs->itemCounts($run),
            ])[0],
            issues: $this->runs->issueCounts($run),
            closeReason: $this->closeReason($run),
            pendingCount: $this->runs->pendingCount($run),
            events: $this->runs->events($run),
        );
    }

    public function books(RunQueryInput $input, ScrapeRun $run): RunBookPage
    {
        $change = $input->type === null ? RunBookChange::Added : RunBookChange::tryFrom($input->type);
        if ($change === null) {
            throw ActionFailed::badRequest([
                'detail' => "type must be 'added' or 'updated'",
            ]);
        }

        return $this->runs->books(
            $run,
            $change,
            page: max(1, $input->page ?? 1),
            perPage: max(1, min($input->perPage ?? self::DEFAULT_PER_PAGE, self::MAX_PER_PAGE)),
        );
    }

    private function closeReason(ScrapeRun $run): ?string
    {
        return match (RunStatus::from($run->status)) {
            RunStatus::Completed => $run->error_count > 0 ? self::COMPLETED_WITH_ERRORS : self::COMPLETED_OK,
            RunStatus::Failed => $this->failureReason($run),
            RunStatus::Running, RunStatus::Paused, RunStatus::Stopping => null,
        };
    }

    private function failureReason(ScrapeRun $run): string
    {
        if ($run->close_reason !== null && $run->close_reason !== '') {
            return $run->close_reason;
        }
        $reason = $this->runs->failureReason($run);

        return $reason === null || $reason === '' ? self::FAILED_WITHOUT_REASON : $reason;
    }
}
