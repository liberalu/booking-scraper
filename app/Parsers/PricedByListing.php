<?php

declare(strict_types=1);

namespace App\Parsers;

/**
 * A parser whose product page answers with the full price even while the book
 * is discounted, so only the listing may write prices.
 */
interface PricedByListing
{
    /**
     * Set on a parsed page whose price was left out on purpose.
     */
    public const string PRICE_LEFT_OUT = '_price_left_out';
}
