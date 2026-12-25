<?php

declare(strict_types=1);

namespace App\Books;

/**
 * Values of books.data_source.
 */
enum DataSource: string
{
    case Ibiblioteka = 'ibiblioteka';
    case ShopInferred = 'shop_inferred';
    case Manual = 'manual';
}
