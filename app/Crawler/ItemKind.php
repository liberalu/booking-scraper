<?php

declare(strict_types=1);

namespace App\Crawler;

/**
 * What a spider decided about a URL.
 */
enum ItemKind: string
{
    /**
     * Found, not judged yet.
     */
    case Url = 'url';
    case Book = 'book';
    /**
     * A bibliographic record rather than something a shop sells.
     */
    case Canonical = 'canonical';
    case NonProduct = 'non_product';
    case Unreachable = 'unreachable';
}
