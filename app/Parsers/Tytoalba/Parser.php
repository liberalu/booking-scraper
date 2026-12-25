<?php

declare(strict_types=1);

namespace App\Parsers\Tytoalba;

use App\Books\BookClassifier;
use App\Crawler\CrawlerTypes;
use App\Parsers\DiscoveryParser;
use App\Parsers\ProductParser;
use App\Parsers\StatesOriginalPrice;
use App\Support\CoverType;
use App\Support\Isbn;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The publisher's own shop on the Verskis platform: one product sitemap, and
 * product pages with JSON-LD and an attribute table.
 *
 * @phpstan-import-type ParsedItem from CrawlerTypes
 */
final class Parser implements DiscoveryParser, ProductParser, StatesOriginalPrice
{
    private const string PUBLISHER = 'Tyto alba';

    /**
     * The breadcrumb root of everything that is a book, sets included.
     */
    private const string BOOK_CATEGORY = 'Knygos';

    /**
     * Only the title says so reliably: some damaged copies sit in regular categories.
     */
    private const string DAMAGED_TITLE = '/\([^)]*DEFEKT/iu';

    /**
     * @return list<string>
     */
    public static function parseSitemapUrls(string $xml, ?callable $fetchChild = null): array
    {
        preg_match_all('/<loc>\s*([^<\s]+)\s*<\/loc>/', $xml, $locations);

        return array_map(
            static fn (string $url): string => html_entity_decode($url, ENT_QUOTES | ENT_XML1, 'UTF-8'),
            $locations[1],
        );
    }

    /**
     * @return array{products: list<ParsedItem>, total: int|null}
     */
    public static function parseCategoryPage(string $body): array
    {
        return [
            'products' => [],
            'total' => null,
        ];
    }

    /**
     * @return ParsedItem
     */
    public static function parseProductPage(string $html): array
    {
        $page = new Crawler(mb_scrub($html, 'UTF-8'));
        $jsonLd = self::jsonLd($page);
        $product = $jsonLd['Product'] ?? [];
        // A book not yet on sale has no offer.
        $offer = self::map($product['offers'] ?? null);
        $categories = self::categories($jsonLd['BreadcrumbList'] ?? []);
        $attributes = self::attributes($page);

        $coverType = $attributes['Įrišimas'] ?? null;
        $pages = $attributes['Puslapių skaičius'] ?? '';
        $year = $attributes['Metai'] ?? '';
        $description = $page->filter('#tab_description');
        $oldPrice = $page->filter('#good_single_prices [data-priceold]');

        // Not from the JSON-LD, which cuts long titles short.
        $title = self::text($page->filter('h1')->text(''));

        $data = [
            'title' => $title,
            'description' => $description->count() > 0 ? $description->html() : null,
            'price' => self::number($offer['price'] ?? null),
            'price_original' => $oldPrice->count() > 0 ? self::number($oldPrice->attr('data-priceold')) : null,
            'in_stock' => str_ends_with(self::text($offer['availability'] ?? null) ?? '', '/InStock'),
            // A damaged copy is its own listing, priced as low as 1 €: under the
            // book's ISBN it would pass for the price of the book.
            'isbn' => preg_match(self::DAMAGED_TITLE, $title ?? '') === 1
                ? null
                : self::isbn($attributes['ISBN'] ?? null, self::text($product['sku'] ?? null)),
            // Not the shop's own SKU: a signed copy often shares it with the regular
            // edition, and one SKU is stored as one listing.
            'sku' => self::text($product['productID'] ?? null),
            'publisher' => self::PUBLISHER,
            'image_url' => self::text($product['image'] ?? null),
            'categories' => $categories,
            'year' => preg_match('/\d{4}/', $year, $m) === 1 ? (int) $m[0] : null,
            'pages' => preg_match('/^\d+/', $pages, $m) === 1 ? (int) $m[0] : null,
            'author' => $attributes['Autorius'] ?? null,
            'cover_type' => $coverType,
            'format' => CoverType::toFormat($coverType) ?? 'book',
            'duration' => null,
            'narrator' => null,
            'translator' => $attributes['Vertė'] ?? null,
            'planned_availability_date' => null,
            'rating' => null,
            'review_count' => null,
        ];

        $classification = BookClassifier::classify($data);
        $isBook = $classification['is_book_product'] || in_array(self::BOOK_CATEGORY, $categories, true);

        return [
            ...$data,
            'is_book_product' => $isBook,
            'book_score' => $classification['score'],
            'book_score_reasons' => $classification['reasons'],
            'type' => $isBook ? 'book' : 'non_book',
        ];
    }

    /**
     * @return array<string, array<mixed>>
     */
    private static function jsonLd(Crawler $page): array
    {
        $entries = [];
        foreach ($page->filter('script[type="application/ld+json"]') as $script) {
            $entry = self::map(json_decode($script->textContent, true));
            $type = self::text($entry['@type'] ?? null);
            if ($type !== null) {
                $entries[$type] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param  array<mixed> $breadcrumbs
     * @return list<string>
     */
    private static function categories(array $breadcrumbs): array
    {
        $names = [];
        foreach (self::map($breadcrumbs['itemListElement'] ?? null) as $crumb) {
            $names[] = self::text(self::map(self::map($crumb)['item'] ?? null)['name'] ?? null);
        }

        // The first crumb is the home page, the last the product itself.
        return array_values(array_filter(array_slice($names, 1, -1), is_string(...)));
    }

    /**
     * Read from the visible cells: the data-attribute-values JSON breaks on a
     * name with an apostrophe.
     *
     * @return array<string, string>
     */
    private static function attributes(Crawler $page): array
    {
        $attributes = [];
        foreach ($page->filter('.product-attributes [data-attribute-name]') as $node) {
            $row = new Crawler($node);
            $values = [];
            foreach ($row->filter('.product-attribute-value > .db') as $value) {
                $values[] = self::text($value->textContent);
            }
            $values = array_filter($values, is_string(...));
            if ($values !== []) {
                $attributes[$row->attr('data-attribute-name') ?? ''] = implode(', ', $values);
            }
        }

        return $attributes;
    }

    /**
     * Many pages name the ISBN only as the SKU; other SKUs are the shop's own codes.
     */
    private static function isbn(?string ...$candidates): ?string
    {
        return array_find($candidates, Isbn::isValid(...));
    }

    private static function number(mixed $value): ?string
    {
        return is_numeric($value) ? (string) $value : null;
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
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
