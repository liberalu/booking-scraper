<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class ShopBookKpis
{
    public function __construct(
        public int $total,
        public int $active,
        public int $missingIsbn,
        public int $missingPrice,
        public int $unreachable,
    ) {
    }

    /**
     * @return array{total: int, active: int, missing_isbn: int, missing_price: int, unreachable: int}
     */
    public function toArray(): array
    {
        return [
            'total' => $this->total,
            'active' => $this->active,
            'missing_isbn' => $this->missingIsbn,
            'missing_price' => $this->missingPrice,
            'unreachable' => $this->unreachable,
        ];
    }
}
