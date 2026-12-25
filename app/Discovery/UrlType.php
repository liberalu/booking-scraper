<?php

declare(strict_types=1);

namespace App\Discovery;

/**
 * Values of discovered_urls.url_type.
 */
enum UrlType: string
{
    case Unknown = 'unknown';
    case Product = 'product';
    case ProductPartial = 'product_partial';
    case NonProduct = 'non_product';
    case Unreachable = 'unreachable';

    public const array ALL = [
        self::Unknown->value, self::Product->value, self::ProductPartial->value, self::NonProduct->value, self::Unreachable->value,
    ];
}
