<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Values of shop_books.match_method.
 */
enum MatchMethod: string
{
    case Isbn = 'isbn';
    case Manual = 'manual';
}
