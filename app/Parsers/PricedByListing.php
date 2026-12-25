<?php

declare(strict_types=1);

namespace App\Parsers;

/**
 * A parser whose product data states the full price even while the book is
 * discounted, so only the shop's search index may write prices.
 */
interface PricedByListing
{
}
