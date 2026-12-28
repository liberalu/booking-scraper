<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\DTO\ReadModel\IssueGroup;
use App\DTO\Request\IssueQueryInput;
use App\Models\ValidationIssue;
use App\Services\Issues\IssueReadService;
use stdClass;

final readonly class IssuesQuery
{
    public function __construct(
        private IssueReadService $issues,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function index(IssueQueryInput $input): array
    {
        return $this->issues->index($input)->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function groups(IssueQueryInput $input): array
    {
        return [
            'groups' => array_map(static fn (IssueGroup $group): array => $group->toArray(), $this->issues->groups($input)),
            'group_by' => $input->groupBy ?? IssueReadService::GROUP_BY_TYPE,
        ];
    }

    /**
     * @return array<string, list<int>>|stdClass
     */
    public function trend(IssueQueryInput $input): array|stdClass
    {
        $trend = $this->issues->trend($input);

        return $trend === [] ? new stdClass() : $trend;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(ValidationIssue $issue): array
    {
        return $this->issues->show($issue)->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function showFailure(int $failureId): array
    {
        return $this->issues->showFailure($failureId)->toArray();
    }
}
