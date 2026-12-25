<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class ShopStats
{
    public function __construct(
        public int $shopBooks = 0,
        public int $active = 0,
        public int $discoveredUrls = 0,
        public int $prices = 0,
        public int $newIssues = 0,
    ) {
    }
}
