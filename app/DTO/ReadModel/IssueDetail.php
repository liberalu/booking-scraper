<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Issues\IssueKind;
use App\Models\DiscoveredUrl;
use App\Models\ShopBook;
use App\Models\ValidationIssue;
use App\Support\IssueMetadata;
use App\Support\RunPresenter;

final readonly class IssueDetail
{
    public function __construct(
        public ValidationIssue $issue,
        public ?DiscoveredUrl $discoveredUrl,
        public ?ShopBook $shopBook,
        public ?IsbnDrift $isbnDrift,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $run = $this->issue->lastSeenRun;

        return [
            'id' => $this->issue->id,
            'kind' => IssueKind::Validation->value,
            'url' => $this->issue->url,
            'field' => $this->issue->field,
            'issue' => $this->issue->issue,
            'raw_value' => $this->issue->raw_value,
            'scrape_run_id' => $run->id,
            'shop_book_id' => $this->shopBook?->id,
            'discovered_url_id' => $this->discoveredUrl?->id,
            'shop_book_title' => $this->shopBook?->title,
            'shop_name' => $run->shop->name,
            'lifecycle_state' => $this->issue->lifecycle_state,
            'acknowledged_at' => RunPresenter::iso($this->issue->acknowledged_at),
            'severity' => IssueMetadata::severity($this->issue->issue),
            'added_at' => RunPresenter::iso($run->started_at),
            'added_ago' => RunPresenter::relative($run->started_at),
            'description' => IssueMetadata::description($this->issue->issue),
            'match_context' => $this->isbnDrift?->toArray(),
        ];
    }
}
