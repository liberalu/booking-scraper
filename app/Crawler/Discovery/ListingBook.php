<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use App\Crawler\CrawlerTypes;

/**
 * The part of a book that a listing card can be trusted with.
 *
 * @phpstan-import-type ParsedItem from CrawlerTypes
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
     *
     * @param  ParsedItem  $product
     * @return ParsedItem
     */
    public static function fields(array $product): array
    {
        $fields = [
            'in_stock' => $product['in_stock'] ?? true,
        ];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $product)) {
                $fields[$field] = $product[$field];
            }
        }
        if (is_array($product['properties'] ?? null)) {
            $fields['properties'] = $product['properties'];
        }

        return $fields;
    }
}
