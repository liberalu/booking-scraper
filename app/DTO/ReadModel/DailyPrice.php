<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

/**
 * The highest price a shop asked for a book on one day.
 */
final readonly class DailyPrice
{
    public function __construct(
        public string $shop,
        public string $date,
        public float $price,
    ) {
    }
}
