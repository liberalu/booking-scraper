<?php

declare(strict_types=1);

namespace App\Books;

/**
 * Values of shop_books.condition. A signed copy is new.
 */
enum ShopBookCondition: string
{
    case New = 'new';
    case Used = 'used';

    /**
     * Shops sell damaged copies as their own listings and say so in brackets: "(knyga su defektais)".
     */
    private const string DAMAGED = '/\s*\([^()]*defekt[^()]*\)*/iu';

    public static function fromTitle(string $title): self
    {
        return preg_match(self::DAMAGED, $title) === 1 ? self::Used : self::New;
    }

    /**
     * The title of the book itself, without the note about this copy.
     */
    public static function bookTitle(string $title): string
    {
        $bare = trim(preg_replace(self::DAMAGED, '', $title) ?? $title);

        return $bare === '' ? $title : $bare;
    }
}
