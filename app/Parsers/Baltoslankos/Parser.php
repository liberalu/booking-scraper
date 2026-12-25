<?php

declare(strict_types=1);

namespace App\Parsers\Baltoslankos;

use App\Books\BookClassifier;
use App\Crawler\CrawlerTypes;
use App\Parsers\DiscoveryParser;
use App\Parsers\ProductParser;
use App\Support\CoverType;
use App\Support\Isbn;

/**
 * Sylius shop behind a Nuxt storefront: listings come from its JSON API, in the
 * hydra form it answers with when a request names no Accept header; product
 * pages carry JSON-LD, a specification table and the Nuxt state.
 *
 * @phpstan-import-type ParsedItem from CrawlerTypes
 */
final class Parser implements DiscoveryParser, ProductParser
{
    private const string BASE_URL = 'https://baltoslankos.lt';
    private const string IMAGE_BASE_URL = 'https://img.baltoslankos.lt/unsafe';
    private const string VARIANT_PHYSICAL = 'physical';
    private const string VARIANT_EBOOK = 'ebook';
    private const string VARIANT_AUDIOBOOK = 'audiobook';

    /**
     * The shop's own product type; anything else it sells (giftcard, giftidea) is not a book.
     */
    private const array BOOK_TYPES = [
        self::VARIANT_PHYSICAL => 'book',
        self::VARIANT_EBOOK => 'ebook',
        self::VARIANT_AUDIOBOOK => 'audio',
    ];

    private const string NON_BOOK = 'non_book';

    /**
     * Breadcrumb roots that group categories and say nothing about the book.
     */
    private const array GROUPING_CATEGORIES = ['Pagrindinis', 'Kategorijos'];

    /**
     * @return list<string>
     */
    public static function parseSitemapUrls(string $xml, ?callable $fetchChild = null): array
    {
        return [];
    }

    /**
     * @return array{products: list<ParsedItem>, total: int|null}
     */
    public static function parseCategoryPage(string $body): array
    {
        $response = self::map(json_decode($body, true));

        $products = [];
        foreach (self::maps($response['hydra:member'] ?? null) as $item) {
            $slug = self::text($item['slug'] ?? null);
            $id = $item['id'] ?? null;
            if ($slug === null || !is_int($id)) {
                continue;
            }

            $variant = self::map($item['defaultVariant'] ?? null);
            $prices = self::map($variant['prices'] ?? null);
            $originalPrices = self::map($prices['originalPrices'] ?? null);
            $variantType = self::text($variant['type'] ?? null);
            $narrators = self::attribute($item, 'narrator');

            $products[] = [
                'url' => self::BASE_URL . '/p/' . $slug . '-' . $id,
                'title' => self::text($item['name'] ?? null),
                // The flat `author` field names only the first of several authors.
                'author' => self::attribute($item, 'author') ?? self::text($item['author'] ?? null),
                'publisher' => self::attribute($item, 'publisher'),
                'price' => self::euros($prices['price'] ?? null),
                'price_original' => self::euros($originalPrices[0] ?? null),
                'in_stock' => ($variant['inStock'] ?? null) === true,
                'sku' => self::text($item['code'] ?? null),
                'image_url' => self::listingImage($item['images'] ?? null),
                'type' => self::BOOK_TYPES[$variantType] ?? self::NON_BOOK,
                // The binding of a paper book is known only to its product page.
                'format' => $variantType === self::VARIANT_PHYSICAL ? null : self::format($variantType, null),
                'categories' => self::names($item['productTaxons'] ?? null),
                'properties' => $narrators === null ? null : [
                    'narrator' => $narrators,
                ],
            ];
        }

        $total = $response['hydra:totalItems'] ?? null;

        return [
            'products' => $products,
            'total' => is_int($total) ? $total : null,
        ];
    }

    /**
     * @return ParsedItem
     */
    public static function parseProductPage(string $html): array
    {
        // One invalid byte would make every /u pattern below match nothing.
        $html = mb_scrub($html, 'UTF-8');

        $graph = self::jsonLdGraph($html);
        $product = self::entry($graph, 'Product');
        $offer = self::maps($product['offers'] ?? null)[0] ?? [];
        $rating = self::map($product['aggregateRating'] ?? null);
        $specs = self::specs($html);
        $variant = self::variant($html);

        $variantType = self::text($variant['type'] ?? null);
        // Audiobooks and e-books repeat the binding of their paper edition.
        $coverType = $variantType === self::VARIANT_PHYSICAL ? $specs['Viršelio tipas'] ?? null : null;
        $pages = $specs['Puslapių skaičius'] ?? '';
        $language = $specs['Kalba'] ?? null;

        $data = [
            // Not from the JSON-LD: a withdrawn product keeps its page but loses its Product entry.
            'title' => self::firstText('/<h1[^>]*class="product-name".*?<\/h1>/su', $html),
            'description' => self::text($product['description'] ?? null),
            'price' => self::number($offer['price'] ?? null),
            'price_original' => self::originalPrice($html),
            'in_stock' => str_ends_with(self::text($offer['availability'] ?? null) ?? '', '/InStock'),
            'isbn' => self::isbn($product['isbn'] ?? null, $specs['ISBN'] ?? null),
            'sku' => self::text($variant['code'] ?? null),
            'publisher' => $specs['Leidėjas'] ?? null,
            'image_url' => self::text($product['image'] ?? null),
            'categories' => self::breadcrumbs($graph),
            'year' => preg_match('/\d{4}/', $specs['Leidimo metai'] ?? '', $year) === 1 ? (int) $year[0] : null,
            'pages' => ctype_digit($pages) ? (int) $pages : null,
            'author' => self::authors($html),
            'cover_type' => $coverType,
            'format' => self::format($variantType, $coverType),
            'duration' => $specs['Trukmė'] ?? null,
            'narrator' => $specs['Įgarsintojas'] ?? null,
            'translator' => $specs['Vertėjas'] ?? null,
            'planned_availability_date' => null,
            'rating' => self::number($rating['ratingValue'] ?? null),
            'review_count' => is_int($rating['reviewCount'] ?? null) ? $rating['reviewCount'] : null,
            'properties' => $language === null ? null : [
                'language' => $language,
            ],
        ];

        $classification = BookClassifier::classify($data);
        $isBook = $variantType === null
            ? $classification['is_book_product']
            : isset(self::BOOK_TYPES[$variantType]);

        return [
            ...$data,
            'is_book_product' => $isBook,
            'book_score' => $classification['score'],
            'book_score_reasons' => $classification['reasons'],
            'type' => $isBook ? self::BOOK_TYPES[$variantType] ?? 'book' : self::NON_BOOK,
        ];
    }

    private static function format(?string $variantType, ?string $coverType): ?string
    {
        return match ($variantType) {
            self::VARIANT_PHYSICAL => CoverType::toFormat($coverType) ?? 'book',
            self::VARIANT_EBOOK, self::VARIANT_AUDIOBOOK => $variantType,
            default => null,
        };
    }

    /**
     * @return list<array<mixed>>
     */
    private static function jsonLdGraph(string $html): array
    {
        if (preg_match('/<script[^>]*type="application\/ld\+json"[^>]*>([^<]*)/', $html, $m) !== 1) {
            return [];
        }

        return self::maps(self::map(json_decode($m[1], true))['@graph'] ?? null);
    }

    /**
     * @param  list<array<mixed>> $graph
     * @return array<mixed>
     */
    private static function entry(array $graph, string $type): array
    {
        return array_find(
            $graph,
            static fn (array $entry): bool => in_array($type, (array) ($entry['@type'] ?? null), true),
        ) ?? [];
    }

    /**
     * @param  list<array<mixed>> $graph
     * @return list<string>
     */
    private static function breadcrumbs(array $graph): array
    {
        $names = self::names(self::entry($graph, 'BreadcrumbList')['itemListElement'] ?? null);
        // The last crumb is the product itself.
        array_pop($names);

        return array_values(array_diff($names, self::GROUPING_CATEGORIES));
    }

    /**
     * The product's own variant from the Nuxt state, a flat list in which
     * objects hold the index of each value. Its own variant precedes those of
     * the books in a bundle and of the recommended products.
     *
     * @return array<string, mixed>
     */
    private static function variant(string $html): array
    {
        if (preg_match('/<script[^>]*id="__NUXT_DATA__"[^>]*>([^<]*)/', $html, $m) !== 1) {
            return [];
        }

        $state = self::map(json_decode($m[1], true));
        foreach ($state as $value) {
            if (is_array($value) && isset($value['type'], $value['code'], $value['inStock'])) {
                return [
                    'type' => is_int($value['type']) ? $state[$value['type']] ?? null : null,
                    'code' => is_int($value['code']) ? $state[$value['code']] ?? null : null,
                ];
            }
        }

        return [];
    }

    /**
     * @return array<string, string|null>
     */
    private static function specs(string $html): array
    {
        preg_match_all(
            '/<tr[^>]*>\s*<th scope="row"[^>]*>([^<]+)<\/th>\s*<td[^>]*>(.*?)<\/td>/su',
            $html,
            $rows,
            PREG_SET_ORDER,
        );

        $specs = [];
        foreach ($rows as [, $label, $value]) {
            $specs[$label] = self::plain($value);
        }

        return $specs;
    }

    private static function authors(string $html): ?string
    {
        preg_match_all('/<a href="\/a\/autorius\/[^>]*class="product-author".*?<\/a>/su', $html, $links);

        return self::joined(array_map(self::plain(...), $links[0]));
    }

    private static function originalPrice(string $html): ?string
    {
        $text = self::firstText('/<li[^>]*data-test="product-price-original-item-0".*?<\/li>/su', $html);
        if ($text === null || preg_match('/(\d[\d\s]*),(\d{2})\s*€/u', $text, $m) !== 1) {
            return null;
        }

        return preg_replace('/\s+/u', '', $m[1]) . '.' . $m[2];
    }

    /**
     * Audiobooks without an ISBN show an internal 200… code in its place.
     */
    private static function isbn(mixed ...$candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $isbn = self::text($candidate);
            if (Isbn::isValid($isbn)) {
                return $isbn;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $item
     */
    private static function attribute(array $item, string $code): ?string
    {
        $values = [];
        foreach (self::maps($item['attributeValues'] ?? null) as $attribute) {
            if (($attribute['attributeCode'] ?? null) === $code) {
                $values[] = self::text($attribute['value'] ?? null);
            }
        }

        return self::joined($values);
    }

    /**
     * @param array<string|null> $names
     */
    private static function joined(array $names): ?string
    {
        $names = array_filter($names, is_string(...));

        return $names === [] ? null : implode(', ', $names);
    }

    private static function listingImage(mixed $images): ?string
    {
        $path = self::text((self::maps($images)[0] ?? [])['path'] ?? null);

        return $path === null ? null : self::IMAGE_BASE_URL . $path;
    }

    private static function euros(mixed $cents): ?string
    {
        return is_int($cents) ? sprintf('%d.%02d', intdiv($cents, 100), $cents % 100) : null;
    }

    private static function number(mixed $value): ?string
    {
        return is_numeric($value) ? (string) $value : null;
    }

    private static function firstText(string $pattern, string $html): ?string
    {
        return preg_match($pattern, $html, $m) === 1 ? self::plain($m[0]) : null;
    }

    private static function plain(string $html): ?string
    {
        return self::text(strip_tags($html));
    }

    private static function text(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $trimmed = preg_replace('/^\s+|\s+$/u', '', $decoded) ?? '';

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return list<string>
     */
    private static function names(mixed $entries): array
    {
        return array_values(array_filter(
            array_map(static fn (array $entry): ?string => self::text($entry['name'] ?? null), self::maps($entries)),
            is_string(...),
        ));
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * @return list<array<mixed>>
     */
    private static function maps(mixed $value): array
    {
        return array_values(array_filter(self::map($value), is_array(...)));
    }
}
