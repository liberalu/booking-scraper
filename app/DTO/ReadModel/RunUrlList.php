<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Enums\UrlItemStatus;
use App\Models\DiscoveredUrl;
use App\Support\RunPresenter;

/**
 * The URLs of one run: its work list while that is kept, otherwise the URLs it was the last to see.
 */
final readonly class RunUrlList
{
    private const string SOURCE_LIVE = 'live';
    private const string SOURCE_HISTORY = 'history';

    /**
     * @param array<string, int>                    $breakdown
     * @param Page<RunUrlItem>|Page<DiscoveredUrl> $urls
     */
    public function __construct(
        public bool $isLive,
        public array $breakdown,
        public string $status,
        public string $sort,
        public string $order,
        public Page $urls,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source' => $this->isLive ? self::SOURCE_LIVE : self::SOURCE_HISTORY,
            'breakdown' => $this->breakdown,
            'status' => $this->status,
            'statuses' => UrlItemStatus::ALL,
            'sort' => $this->sort,
            'order' => $this->order,
            'rows' => array_map($this->row(...), $this->urls->items),
            ...$this->urls->meta(),
        ];
    }

    /**
     * @return array<string, bool|float|int|string|null>
     */
    private function row(RunUrlItem|DiscoveredUrl $url): array
    {
        return $url instanceof RunUrlItem ? $url->toArray() : [
            'id' => $url->id,
            'url' => $url->url,
            'url_type' => $url->url_type,
            'last_http_status' => $url->last_http_status,
            'last_checked_at' => RunPresenter::iso($url->last_checked_at),
        ];
    }
}
