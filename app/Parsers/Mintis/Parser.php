<?php

declare(strict_types=1);

namespace App\Parsers\Mintis;

use App\Books\BookClassifier;
use App\Crawler\CrawlerTypes;
use App\Parsers\DiscoveryParser;
use App\Parsers\ProductParser;
use App\Parsers\StatesOriginalPrice;
use App\Support\CoverType;
use App\Support\Isbn;
use Symfony\Component\DomCrawler\Crawler;

/**
 * PrestaShop: the product page carries the whole product as JSON in a data-product attribute.
 *
 * @phpstan-import-type ParsedItem from CrawlerTypes
 */
final class Parser implements DiscoveryParser, ProductParser, StatesOriginalPrice
{
    private const string UNAVAILABLE = 'unavailable';

    /**
     * @return list<string>
     */
    public static function parseSitemapUrls(string $content, ?callable $fetchChild = null): array
    {
        preg_match_all('~<loc>(?:<!\[CDATA\[)?\s*([^<\]\s]+)~', $content, $locations);

        return $locations[1];
    }

    /**
     * @return array{products: list<ParsedItem>, total: int|null}
     */
    public static function parseCategoryPage(string $content): array
    {
        return [
            'products' => [],
            'total' => null,
        ];
    }

    /**
     * @return ParsedItem
     */
    public static function parseProductPage(string $content): array
    {
        $json = (new Crawler($content))->filter('[data-product]');
        $product = self::map(json_decode($json->count() > 0 ? (string) $json->attr('data-product') : '', true));
        $features = self::features($product['features'] ?? null);

        $coverType = $features['Įrišimas'] ?? null;
        $category = self::text($product['category_name'] ?? null);
        $cover = self::map(self::map($product['cover'] ?? null)['large'] ?? null);
        $data = [
            'title' => self::text($product['name'] ?? null),
            'author' => $features['Autorius'] ?? null,
            'description' => self::text($product['description'] ?? null)
                ?? self::text($product['description_short'] ?? null),
            'price' => self::text($product['price_amount'] ?? null),
            'price_original' => ($product['has_discount'] ?? false) === true
                ? self::text($product['price_without_reduction'] ?? null)
                : null,
            'in_stock' => ($product['availability'] ?? self::UNAVAILABLE) !== self::UNAVAILABLE,
            'isbn' => Isbn::firstIn(($features['ISBN / EAN'] ?? '') . ' ' . ($features['ean13'] ?? '')),
            'sku' => self::text($product['id_product'] ?? null),
            'publisher' => self::unquote($features['Leidykla'] ?? null),
            'image_url' => self::text($cover['url'] ?? null),
            'categories' => $category === null ? [] : [$category],
            'year' => self::number('/\b(?:19|20)\d{2}\b/', $features['Leidimo metai'] ?? ''),
            'pages' => self::number('/\d+/', $features['Psl.'] ?? ''),
            'cover_type' => $coverType,
            'format' => CoverType::toFormat($coverType),
        ];

        $classification = BookClassifier::classify($data);

        return [
            ...$data,
            'is_book_product' => $classification['is_book_product'],
            'book_score' => $classification['score'],
            'book_score_reasons' => $classification['reasons'],
            'type' => $classification['is_book_product'] ? 'book' : 'non_book',
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function features(mixed $features): array
    {
        $values = [];
        foreach (is_array($features) ? $features : [] as $feature) {
            $feature = self::map($feature);
            $name = self::text($feature['name'] ?? null);
            $value = self::text($feature['value'] ?? null);
            if ($name !== null && $value !== null) {
                // A feature with several values, such as two authors, comes as several rows.
                $values[$name] = isset($values[$name]) ? $values[$name] . ', ' . $value : $value;
            }
        }

        return $values;
    }

    private static function unquote(?string $value): ?string
    {
        return $value === null ? null : preg_replace('/^[„“"]+|[“”"]+$/u', '', $value);
    }

    private static function number(string $pattern, string $text): ?int
    {
        return preg_match($pattern, $text, $match) === 1 ? (int) $match[0] : null;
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
