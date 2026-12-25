<?php

declare(strict_types=1);

namespace App\DTO\Result;

final readonly class UnlinkedListing
{
    public function __construct(
        public int $shopBookId,
        public ?int $previousBookId,
    ) {
    }

    /**
     * @return array{shop_book_id: int, previous_book_id: int|null, changed: bool}
     */
    public function toArray(): array
    {
        return [
            'shop_book_id' => $this->shopBookId,
            'previous_book_id' => $this->previousBookId,
            'changed' => $this->previousBookId !== null,
        ];
    }
}
