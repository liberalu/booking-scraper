<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\DiscoveredUrl;
use App\Support\UrlPresenter;

final readonly class UrlList
{
    /**
     * @param Page<DiscoveredUrl> $urls
     */
    public function __construct(
        public Page $urls,
        public UrlStats $stats,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'urls' => array_map(UrlPresenter::toArray(...), $this->urls->items),
            ...$this->urls->meta(),
            'stats' => $this->stats->toArray(),
        ];
    }
}
