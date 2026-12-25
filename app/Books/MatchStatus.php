<?php

declare(strict_types=1);

namespace App\Books;

/**
 * Values of shop_books.match_status.
 */
enum MatchStatus: string
{
    case Unmatched = 'unmatched';
    case Matched = 'matched';
    case Uncertain = 'uncertain';
}
