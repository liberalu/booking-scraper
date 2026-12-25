<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\DTO\ReadModel\ShopSummary;
use App\Models\Shop;
use App\Services\Shops\ShopReadService;

final readonly class ShopsQuery
{
    public function __construct(
        private ShopReadService $shops,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function index(): array
    {
        return [
            'shops' => array_map(
                fn (ShopSummary $shop): array => $shop->toArray($this->shops->discoverStrategies($shop->shop)),
                $this->shops->index(),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Shop $shop): array
    {
        return $this->shops->show($shop)->toArray();
    }
}
