<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use App\DTO\ParsedProduct;

/**
 * The part of a book that a listing card can be trusted with.
 */
final class ListingBook
{
    private const array FIELDS = [
        'title', 'author', 'price', 'price_original', 'image_url',
        'type', 'sku', 'isbn', 'publisher', 'year', 'format',
        'description', 'categories',
    ];

    /**
     * Only fields the card has: a missing one must not clear what the product page said.
     */
    public static function from(ParsedProduct $card): ParsedProduct
    {
        $fields = [
            'in_stock' => $card->fields['in_stock'] ?? true,
        ];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $card->fields)) {
                $fields[$field] = $card->fields[$field];
            }
        }
        if (is_array($card->fields['properties'] ?? null)) {
            $fields['properties'] = $card->fields['properties'];
        }

        return new ParsedProduct($fields);
    }
}
