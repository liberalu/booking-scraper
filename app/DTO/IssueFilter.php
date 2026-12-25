<?php

declare(strict_types=1);

namespace App\DTO;

use App\Issues\IssueKind;
use App\Issues\IssueSeverity;

/**
 * Which issues to list; null and '' leave a criterion out.
 */
final readonly class IssueFilter
{
    /**
     * @param string $state a LifecycleState value or LifecycleState::FILTER_OPEN; anything else lists every state
     */
    public function __construct(
        public ?IssueKind $kind,
        public string $state,
        public ?int $shopId,
        public string $issueType,
        public ?int $runId,
        public string $search,
        public ?IssueSeverity $severity,
        public ?string $urlType,
        public ?string $bookType,
    ) {
    }
}
