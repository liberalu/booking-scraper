<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class BookStatistics
{
    /**
     * @param int $enriched books known from more than a shop's listing
     * @param int $listings shop books linked to any book
     */
    public function __construct(
        public int $total,
        public int $enriched,
        public int $multiShop,
        public int $singleShop,
        public int $listings,
        public int $conflicts,
    ) {
    }

    /**
     * @return array<string, int|float>
     */
    public function toArray(): array
    {
        $listedBooks = $this->multiShop + $this->singleShop;

        return [
            'total' => $this->total,
            'enriched' => $this->enriched,
            'enriched_pct' => $this->total > 0 ? round($this->enriched / $this->total * 100, 1) : 0,
            'multi_shop' => $this->multiShop,
            'single_shop' => $this->singleShop,
            'avg_shops' => $listedBooks > 0 ? round($this->listings / $listedBooks, 1) : 0,
            'conflicts' => $this->conflicts,
        ];
    }
}
