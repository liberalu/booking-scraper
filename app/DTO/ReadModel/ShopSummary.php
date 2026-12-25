<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\Shop;
use App\Support\RunPresenter;

final readonly class ShopSummary
{
    public function __construct(
        public Shop $shop,
        public ShopStats $stats,
    ) {
    }

    /**
     * The shop's card on the overview page.
     *
     * @return array<string, int|string>
     */
    public function toCard(): array
    {
        $last = $this->shop->latestScrapeRun;

        return [
            'name' => $this->shop->name,
            'books' => $this->stats->shopBooks,
            'active' => $this->stats->active,
            'issues' => $this->stats->newIssues,
            'last_run_ago' => RunPresenter::relative($last?->started_at),
            'last_run_status' => RunPresenter::lastStatus($last),
        ];
    }

    /**
     * @param  list<string>  $discoverStrategies
     * @return array<string, int|list<string>|string>
     */
    public function toArray(array $discoverStrategies): array
    {
        $last = $this->shop->latestScrapeRun;

        return [
            'id' => $this->shop->id,
            'name' => $this->shop->name,
            'base_url' => $this->shop->base_url,
            'books' => $this->stats->shopBooks,
            'active' => $this->stats->active,
            'discovered_urls' => $this->stats->discoveredUrls,
            'prices' => $this->stats->prices,
            'last_run_ago' => RunPresenter::relative($last?->started_at),
            'last_run_status' => RunPresenter::lastStatus($last),
            'discover_strategies' => $discoverStrategies,
        ];
    }
}
