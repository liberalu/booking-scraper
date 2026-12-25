<?php

declare(strict_types=1);

namespace App\Parsers;

/**
 * A parser whose listing and product pages both show the price before the
 * discount, so a price without one means the discount is over. Elsewhere a
 * missing original price only means that page does not show it.
 */
interface StatesOriginalPrice
{
}
