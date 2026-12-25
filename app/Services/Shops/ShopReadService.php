<?php

declare(strict_types=1);

namespace App\Services\Shops;

use App\DTO\ReadModel\ShopDetail;
use App\DTO\ReadModel\ShopStats;
use App\DTO\ReadModel\ShopSummary;
use App\Models\Shop;
use App\Repositories\DashboardStatisticsRepository;
use App\Repositories\ShopRepository;
use App\Services\Runs\RunSummaryService;
use App\Support\Config;
use Throwable;

final readonly class ShopReadService
{
    /**
     * In the order the dashboard offers them.
     */
    private const array DISCOVER_STRATEGIES = [
        'sitemap', 'categories', 'graphql', 'lupasearch', 'ibiblioteka_api', 'full_crawl',
    ];

    private const array REPORTED_FIELDS = ['author', 'isbn', 'year', 'publisher', 'format', 'description', 'image_url'];
    private const int RECENT_RUNS = 20;

    public function __construct(
        private ShopRepository $shops,
        private DashboardStatisticsRepository $statistics,
        private RunSummaryService $runs,
    ) {
    }

    /**
     * @return list<ShopSummary>
     */
    public function index(): array
    {
        $stats = $this->statistics->shopStatsByShop();

        return array_map(
            static fn (Shop $shop): ShopSummary => new ShopSummary($shop, $stats[$shop->id] ?? new ShopStats()),
            $this->shops->allByName(),
        );
    }

    public function show(Shop $shop): ShopDetail
    {
        return new ShopDetail(
            shop: $shop,
            stats: $this->statistics->shopStatsByShop()[$shop->id] ?? new ShopStats(),
            fields: $this->statistics->completeness(self::REPORTED_FIELDS, $shop->id),
            recentRuns: $this->runs->summarize($this->statistics->recentRuns(self::RECENT_RUNS, $shop->id)),
            rateSettings: $this->shops->settings($shop),
            discoverStrategies: $this->discoverStrategies($shop),
        );
    }

    /**
     * @return list<string> none for a shop without a config file
     */
    public function discoverStrategies(Shop $shop): array
    {
        try {
            $config = Config::forShop($shop->name);
        } catch (Throwable) {
            return [];
        }

        return array_values(array_filter(self::DISCOVER_STRATEGIES, $config->hasStrategy(...)));
    }
}
