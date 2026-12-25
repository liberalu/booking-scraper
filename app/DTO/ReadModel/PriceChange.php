<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Support\RunPresenter;
use Carbon\CarbonInterface;

final readonly class PriceChange
{
    public function __construct(
        public int $shopBookId,
        public string $title,
        public string $shop,
        public float $previousPrice,
        public float $newPrice,
        public float $change,
        public CarbonInterface $scrapedAt,
    ) {
    }

    /**
     * @return array<string, float|int|string|null>
     */
    public function toArray(): array
    {
        return [
            'shop_book_id' => $this->shopBookId,
            'title' => $this->title,
            'shop' => $this->shop,
            'prev_price' => $this->previousPrice,
            'new_price' => $this->newPrice,
            'change' => $this->change,
            'scraped_at' => RunPresenter::iso($this->scrapedAt),
            'scraped_ago' => RunPresenter::relative($this->scrapedAt),
        ];
    }
}
