<?php

declare(strict_types=1);

namespace App\Books;

/**
 * Values of shop_books.type.
 */
enum ShopBookType: string
{
    case Book = 'book';
    case Audio = 'audio';
    case Ebook = 'ebook';
    case NonBook = 'non_book';

    public const array ALL = [self::Book->value, self::Audio->value, self::Ebook->value, self::NonBook->value];
}
