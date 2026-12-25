<?php

declare(strict_types=1);

namespace App\DTO\Result;

final readonly class LinkedListing
{
    public function __construct(
        public int $shopBookId,
        public int $bookId,
        public string $shop,
        public bool $isChanged,
    ) {
    }

    /**
     * @return array{shop_book_id: int, book_id: int, shop: string, changed: bool}
     */
    public function toArray(): array
    {
        return [
            'shop_book_id' => $this->shopBookId,
            'book_id' => $this->bookId,
            'shop' => $this->shop,
            'changed' => $this->isChanged,
        ];
    }
}
