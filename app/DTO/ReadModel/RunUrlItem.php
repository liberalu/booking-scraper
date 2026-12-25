<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\ScrapeUrlItem;
use App\Support\RunPresenter;

/**
 * One URL of a run's work list, with what the list itself does not store.
 */
final readonly class RunUrlItem
{
    public function __construct(
        public ScrapeUrlItem $item,
        public ?string $errorReason,
        public ?string $title = null,
        public ?int $shopBookId = null,
    ) {
    }

    public function durationSeconds(): ?float
    {
        return $this->item->claimed_at !== null && $this->item->done_at !== null
            ? $this->item->claimed_at->diffInSeconds($this->item->done_at, true)
            : null;
    }

    /**
     * @return array<string, bool|float|int|string|null>
     */
    public function toArray(): array
    {
        $duration = $this->durationSeconds();

        return [
            'url' => $this->item->url,
            'title' => $this->title,
            'status' => $this->item->status,
            'url_type' => $this->item->url_type,
            'claimed_at' => RunPresenter::iso($this->item->claimed_at),
            'done_at' => RunPresenter::iso($this->item->done_at),
            'http_status' => $this->item->http_status,
            'error_reason' => $this->errorReason,
            'duration_ms' => $duration === null ? null : (int) ($duration * 1000),
            'request_delay_s' => $this->item->request_delay_s,
            'delay_source' => $this->item->delay_source,
            'response_bytes' => $this->item->response_bytes,
            'item_id' => $this->item->id,
            'discovered_url_id' => $this->item->discovered_url_id,
            'shop_book_id' => $this->shopBookId,
            'attempts' => $this->item->attempts,
        ];
    }
}
