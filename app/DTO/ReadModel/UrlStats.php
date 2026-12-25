<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class UrlStats
{
    public function __construct(
        public int $total,
        public int $inShopBooks,
        public int $failing,
    ) {
    }

    /**
     * @return array{total: int, in_shop_books: int, not_in_shop_books: int, failed: int}
     */
    public function toArray(): array
    {
        return [
            'total' => $this->total,
            'in_shop_books' => $this->inShopBooks,
            'not_in_shop_books' => $this->total - $this->inShopBooks,
            'failed' => $this->failing,
        ];
    }
}
