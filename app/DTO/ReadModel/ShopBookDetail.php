<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\DiscoveredUrl;
use App\Models\Price;
use App\Models\ShopBook;
use App\Models\ShopBookChange;
use App\Models\UrlClassification;
use App\Models\ValidationIssue;
use App\Support\BookPresenter;
use App\Support\IssueMetadata;
use App\Support\RunPresenter;

final readonly class ShopBookDetail
{
    /**
     * @param list<ValidationIssue>      $issues
     * @param list<Price>                $prices     oldest first
     * @param list<ShopBookChange>       $changes    newest first
     * @param array<string, string|null> $attributes
     * @param int                        $runCount   runs that touched the book, of which $runs are the newest
     * @param list<RunSummary>           $runs
     */
    public function __construct(
        public ShopBook $book,
        public array $issues,
        public array $prices,
        public array $changes,
        public array $attributes,
        public ?DiscoveredUrl $url,
        public int $urlCount,
        public int $runCount,
        public array $runs,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...BookPresenter::toArray($this->book),
            'issues' => count($this->issues),
            'issues_list' => array_map($this->issue(...), $this->issues),
            'price_history' => array_map(static fn (Price $price): array => [
                'scraped_at' => RunPresenter::iso($price->scraped_at),
                'price' => (float) $price->price,
                'in_stock' => $price->in_stock,
            ], $this->prices),
            'changes' => array_map(static fn (ShopBookChange $change): array => [
                'field' => $change->field,
                'old_value' => $change->old_value,
                'new_value' => $change->new_value,
                'changed_at' => RunPresenter::iso($change->changed_at),
            ], $this->changes),
            'description' => $this->book->description,
            'image_url' => $this->book->image_url,
            'categories' => $this->book->categories,
            'attributes' => (object) $this->attributes,
            'url_count' => $this->urlCount,
            'run_count' => $this->runCount,
            'runs' => array_map(static fn (RunSummary $run): array => $run->toArray(), $this->runs),
            'discovery_url' => $this->url?->url,
            'url_status' => $this->url?->url_type,
            'url_fail_count' => $this->url->fail_count ?? 0,
            'classification' => $this->classification($this->url?->classification),
        ];
    }

    /**
     * @return array<string, int|string|null>
     */
    private function issue(ValidationIssue $issue): array
    {
        return [
            'id' => $issue->id,
            'issue' => $issue->issue,
            'field' => $issue->field,
            'raw_value' => $issue->raw_value,
            'lifecycle_state' => $issue->lifecycle_state,
            'scrape_run_id' => $issue->last_seen_run_id,
            'severity' => IssueMetadata::severity($issue->issue),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function classification(?UrlClassification $classification): ?array
    {
        return $classification instanceof UrlClassification ? [
            'book_score' => $classification->book_score,
            'is_book_product' => $classification->is_book_product,
            'reasons' => $classification->reasons,
            'classified_at' => RunPresenter::iso($classification->classified_at),
            'classified_ago' => RunPresenter::relative($classification->classified_at),
        ] : null;
    }
}
