<?php

declare(strict_types=1);

namespace App\Services\Issues;

use App\DTO\Request\IssueMutationInput;
use App\DTO\Result\IssueState;
use App\DTO\Result\RescrapeUrls;
use App\DTO\Result\SnoozedIssue;
use App\Enums\LifecycleState;
use App\Exceptions\ActionFailed;
use App\Models\ValidationIssue;
use App\Repositories\IssueRepository;
use Illuminate\Support\Facades\Date;

final readonly class IssueMutationsService
{
    private const array LIFECYCLE_STATES = LifecycleState::ALL;
    private const array SNOOZE_DAYS = [7, 30, 90];

    public function __construct(
        private IssueRepository $issues,
    ) {
    }

    public function lifecycle(IssueMutationInput $input, ValidationIssue $issue): IssueState
    {
        $state = $this->lifecycleState($input);
        $issueId = $issue->id;
        $this->issues->setLifecycle($issue, $state);

        return new IssueState($issueId, $state);
    }

    public function failureLifecycle(IssueMutationInput $input, int $failureId): IssueState
    {
        $state = $this->lifecycleState($input);
        if (!$this->issues->setFailureLifecycle($failureId, $state)) {
            throw ActionFailed::notFound([
                'detail' => 'Issue not found',
            ]);
        }

        return new IssueState($failureId, $state);
    }

    public function snooze(IssueMutationInput $input, ValidationIssue $issue): SnoozedIssue
    {
        if (!in_array($input->days, self::SNOOZE_DAYS, true)) {
            throw ActionFailed::unprocessable([
                'detail' => 'days must be 7, 30, or 90',
            ]);
        }

        $until = Date::now('UTC')->addDays($input->days);
        $this->issues->snooze($issue, $until);

        return new SnoozedIssue($until, $input->days);
    }

    /**
     * @return int how many issues were acknowledged
     */
    public function bulkAcknowledge(IssueMutationInput $input): int
    {
        return $this->bulkMove($input, LifecycleState::New, LifecycleState::Acknowledged);
    }

    /**
     * @return int how many issues are new again
     */
    public function bulkUnacknowledge(IssueMutationInput $input): int
    {
        return $this->bulkMove($input, LifecycleState::Acknowledged, LifecycleState::New);
    }

    public function bulkRescrape(IssueMutationInput $input): RescrapeUrls
    {
        $issueType = $this->issueType($input);
        if ($input->shop === '') {
            throw ActionFailed::unprocessable([
                'detail' => 'shop is required',
            ]);
        }

        return new RescrapeUrls($this->issues->productUrls($issueType, $this->requiredShopId($input->shop)));
    }

    private function lifecycleState(IssueMutationInput $input): string
    {
        if (!in_array($input->state, self::LIFECYCLE_STATES, true)) {
            throw ActionFailed::badRequest([
                'detail' => "state must be one of {'" . implode("', '", self::LIFECYCLE_STATES) . "'}",
            ]);
        }

        return $input->state;
    }

    private function bulkMove(IssueMutationInput $input, LifecycleState $from, LifecycleState $to): int
    {
        return $this->issues->bulkSetLifecycle(
            $this->issueType($input),
            $from->value,
            $to->value,
            $input->shop === '' ? null : $this->requiredShopId($input->shop),
        );
    }

    private function issueType(IssueMutationInput $input): string
    {
        if ($input->issueType === '') {
            throw ActionFailed::unprocessable([
                'detail' => 'issue_type is required',
            ]);
        }

        return $input->issueType;
    }

    private function requiredShopId(string $name): int
    {
        return $this->issues->shopIdByName($name) ?? throw ActionFailed::notFound([
            'detail' => "Unknown shop: {$name}",
        ]);
    }
}
