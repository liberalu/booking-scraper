<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class BookPriceHistory
{
    /**
     * @param list<DailyPrice> $prices by shop, then by date
     */
    public function __construct(
        public int $bookId,
        public array $prices,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $series = [];
        foreach ($this->prices as $price) {
            $series[$price->shop]['shop'] = $price->shop;
            $series[$price->shop]['series'][] = [
                'date' => $price->date,
                'price' => $price->price,
            ];
        }

        return [
            'book_id' => $this->bookId,
            'series' => array_values($series),
        ];
    }
}
