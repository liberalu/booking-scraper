<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Issues\IssueKind;
use App\Support\IssueMetadata;
use App\Support\RunPresenter;
use Carbon\CarbonInterface;

/**
 * A validation issue or a scrape failure, in the shape the issue list shows both.
 */
final readonly class ListedIssue
{
    public function __construct(
        public int $id,
        public IssueKind $kind,
        public string $url,
        public string $field,
        public string $issue,
        public ?string $rawValue,
        public ?string $errorReason,
        public ?int $httpStatus,
        public int $runId,
        public ?int $shopBookId,
        public ?string $shopBookTitle,
        public ?int $shopId,
        public ?string $shopName,
        public ?string $urlType,
        public ?string $bookType,
        public string $lifecycleState,
        public string $severity,
        public ?CarbonInterface $addedAt,
    ) {
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'url' => $this->url,
            'field' => $this->field,
            'issue' => $this->issue,
            'raw_value' => $this->rawValue,
            'error_reason' => $this->errorReason,
            'http_status' => $this->httpStatus,
            'scrape_run_id' => $this->runId,
            'shop_book_id' => $this->shopBookId,
            'shop_book_title' => $this->shopBookTitle,
            'shop_id' => $this->shopId,
            'shop_name' => $this->shopName,
            'url_type' => $this->urlType,
            'book_type' => $this->bookType,
            'lifecycle_state' => $this->lifecycleState,
            'severity' => $this->severity,
            'added_at' => RunPresenter::iso($this->addedAt),
            'added_ago' => RunPresenter::relative($this->addedAt),
            'description' => IssueMetadata::description($this->issue),
        ];
    }
}
