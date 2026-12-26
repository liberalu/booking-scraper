<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ReadModel\UrlDetail;
use App\Enums\UrlItemStatus;
use App\Models\DiscoveredUrl;
use App\Models\ScrapeUrlItem;

final class UrlDetailReadRepository
{
    private const int HISTORY_LIMIT = 20;

    public function show(DiscoveredUrl $url): UrlDetail
    {
        $checks = ScrapeUrlItem::with('run')
            ->select('scrape_url_items.*')
            ->join('scrape_runs', 'scrape_runs.id', '=', 'scrape_url_items.run_id')
            ->where('scrape_url_items.discovered_url_id', $url->id)
            ->whereIn('scrape_url_items.status', UrlItemStatus::FINISHED)
            ->latest('scrape_runs.started_at')
            ->limit(self::HISTORY_LIMIT)
            ->get();

        return new UrlDetail($url->load(['shop', 'shopBook', 'classification']), array_values($checks->all()));
    }
}
