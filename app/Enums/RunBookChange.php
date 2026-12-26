<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a run did to a shop book.
 */
enum RunBookChange: string
{
    case Added = 'added';
    case Updated = 'updated';
}
