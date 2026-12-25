<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class CatalogueTotals
{
    public function __construct(
        public int $shopBooks,
        public int $activeShopBooks,
        public int $withIsbn,
        public int $prices,
    ) {
    }

    /**
     * @return array{total_shop_books: int, active_shop_books: int, with_isbn: int, total_prices: int}
     */
    public function toArray(): array
    {
        return [
            'total_shop_books' => $this->shopBooks,
            'active_shop_books' => $this->activeShopBooks,
            'with_isbn' => $this->withIsbn,
            'total_prices' => $this->prices,
        ];
    }
}
