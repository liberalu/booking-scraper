<?php

declare(strict_types=1);

namespace App\Parsers\Obuolys;

use App\Books\BookClassifier;
use App\Crawler\CrawlerTypes;
use App\Parsers\DiscoveryParser;
use App\Parsers\ProductParser;
use App\Parsers\ScanUrlRewriter;
use App\Parsers\StatesOriginalPrice;
use App\Support\CoverType;
use App\Support\Isbn;

/**
 * Shopify. The products.json listing has everything but the barcode, which holds the ISBN of the paper
 * books whose SKU does not; the scan reads it from Shopify's /products/<handle>.js.
 *
 * @phpstan-import-type ParsedItem from CrawlerTypes
 */
final class Parser implements DiscoveryParser, ProductParser, ScanUrlRewriter, StatesOriginalPrice
{
    private const string PRODUCT_URL = 'https://obuolys.lt/products/';
    private const string PAPER = 'Books';
    private const string NON_BOOK = 'non_book';

    /**
     * The shop also sells cards, postcards, sets, fees and subscriptions.
     */
    private const array BOOK_TYPES = [
        self::PAPER => 'book',
        'E-knyga' => 'ebook',
        'Audioknyga' => 'audio',
    ];

    private const array DIGITAL_FORMATS = [
        'E-knyga' => 'ebook',
        'Audioknyga' => 'audiobook',
    ];
    private const string TAG_GENRE = 'zanras:';
    private const string TAG_NARRATOR = 'diktorius:';
    private const string TAG_COVER = '_virseliai';

    /**
     * @return list<string>
     */
    public static function parseSitemapUrls(string $content, ?callable $fetchChild = null): array
    {
        return [];
    }

    /**
     * @return array{url: string, headers: array<string, string>}
     */
    public static function rewriteScanUrl(string $url): array
    {
        return [
            'url' => $url . '.js',
            'headers' => [
                'Accept' => 'application/json',
            ],
        ];
    }

    /**
     * @return array{products: list<ParsedItem>, total: int|null}
     */
    public static function parseCategoryPage(string $content): array
    {
        $products = [];
        foreach (self::map(self::map(json_decode($content, true))['products'] ?? null) as $item) {
            $item = self::map($item);
            $handle = self::text($item['handle'] ?? null);
            if ($handle === null) {
                continue;
            }
            $variant = self::map(self::map($item['variants'] ?? null)[0] ?? null);
            $image = self::map(self::map($item['images'] ?? null)[0] ?? null);

            $product = [
                'url' => self::PRODUCT_URL . $handle,
                ...self::common($item, self::text($item['product_type'] ?? null)),
                'description' => self::text($item['body_html'] ?? null),
                'price' => self::text($variant['price'] ?? null),
                'price_original' => self::text($variant['compare_at_price'] ?? null),
                'image_url' => self::text($image['src'] ?? null),
            ];
            if ($product['isbn'] === null) {
                // Absent rather than null, so a rescan of the listing keeps the ISBN a scan found.
                unset($product['isbn']);
            }
            $products[] = $product;
        }

        return [
            'products' => $products,
            'total' => null,
        ];
    }

    /**
     * @return ParsedItem
     */
    public static function parseProductPage(string $content): array
    {
        $item = self::map(json_decode($content, true));
        if (!isset($item['handle'])) {
            return [
                'title' => null,
                'is_book_product' => false,
                'book_score' => 0,
                'book_score_reasons' => [[
                    'key' => self::REASON_API_ERROR,
                    'points' => 0,
                ]],
            ];
        }

        $variant = self::map(self::map($item['variants'] ?? null)[0] ?? null);
        $image = self::text($item['featured_image'] ?? null);
        $data = [
            ...self::common($item, self::text($item['type'] ?? null)),
            'description' => self::text($item['description'] ?? null),
            'price' => self::cents($variant['price'] ?? null),
            'price_original' => self::cents($variant['compare_at_price'] ?? null),
            'image_url' => $image !== null && str_starts_with($image, '//') ? 'https:' . $image : $image,
        ];
        $classification = BookClassifier::classify($data);

        return [
            ...$data,
            'is_book_product' => $data['type'] !== self::NON_BOOK,
            'book_score' => $classification['score'],
            'book_score_reasons' => $classification['reasons'],
        ];
    }

    /**
     * The fields both Shopify formats spell the same way.
     *
     * @param  array<mixed> $item
     * @return array{title: string|null, sku: string|null, isbn: string|null, publisher: string|null, in_stock: bool, type: string, format: string|null, categories: list<string>, properties: array{narrator: string}|null}
     */
    private static function common(array $item, ?string $productType): array
    {
        $variants = array_map(self::map(...), array_values(self::map($item['variants'] ?? null)));
        $sku = self::text($variants[0]['sku'] ?? null);
        $barcode = self::text($variants[0]['barcode'] ?? null);
        $tags = array_values(array_filter(self::map($item['tags'] ?? null), is_string(...)));
        $narrators = self::tagged($tags, self::TAG_NARRATOR);
        $cover = array_find($tags, static fn (string $tag): bool => str_ends_with($tag, self::TAG_COVER));

        return [
            'title' => self::text($item['title'] ?? null),
            'sku' => $sku,
            'isbn' => Isbn::firstIn($barcode . ' ' . $sku),
            'publisher' => self::text($item['vendor'] ?? null),
            'in_stock' => array_any($variants, static fn (array $variant): bool => ($variant['available'] ?? false) === true),
            'type' => self::BOOK_TYPES[$productType] ?? self::NON_BOOK,
            'format' => $productType === self::PAPER
                ? CoverType::toFormat($cover)
                : self::DIGITAL_FORMATS[$productType] ?? null,
            'categories' => self::tagged($tags, self::TAG_GENRE),
            'properties' => $narrators === [] ? null : [
                'narrator' => implode(', ', $narrators),
            ],
        ];
    }

    /**
     * @param  list<string> $tags
     * @return list<string>
     */
    private static function tagged(array $tags, string $prefix): array
    {
        $matching = array_filter($tags, static fn (string $tag): bool => str_starts_with($tag, $prefix));

        return array_values(array_map(static fn (string $tag): string => trim(substr($tag, strlen($prefix))), $matching));
    }

    private static function cents(mixed $value): ?string
    {
        return is_int($value) ? number_format($value / 100, 2, '.', '') : null;
    }

    private static function text(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
