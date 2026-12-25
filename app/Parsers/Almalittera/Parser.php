<?php

declare(strict_types=1);

namespace App\Parsers\Almalittera;

use App\Books\BookClassifier;
use App\Crawler\CrawlerTypes;
use App\Parsers\DiscoveryParser;
use App\Parsers\ProductParser;
use App\Support\CoverType;

/**
 * @phpstan-import-type ParsedItem from CrawlerTypes
 */
final class Parser implements DiscoveryParser, ProductParser
{
    private const string BASE_URL = 'https://almalittera.lt';
    private const array PLACEHOLDER_VENDORS = ['nėra autoriaus', 'nera autoriaus'];
    private const array EBOOK_MARKERS = ['EPUB'];
    private const array AUDIO_TYPES = ['MP3', 'AUDIOBOOK'];
    private const array NON_BOOK_MARKERS = [
        'zaisl', 'zaidim', 'delion', 'sasiuvin', 'kortel', 'zemelap', 'rastin',
        'kalendor', 'atviruk', 'hobio', 'popier', 'lavinam', 'dovan', 'puodel',
        'vinil',
    ];

    /**
     * The publisher numbers its own books 111xxxx and e-books 110xxxxx. Records, clothes and bags
     * are 5xxxxxx, the gift voucher and the packing fee 21001xxx.
     */
    private const string GOODS_SKU = '/^0*(?:5\d{6}|21001\d{3})$/D';

    /**
     * Stationery numbered like the books, some of it with an ISBN. "Storas sąsiuvinis" is a novel,
     * so an exercise book is recognised by its ruling.
     */
    private const string GOODS_TITLE = '/^natų sąsiuvinis|sąsiuvinis\b.*(?:langeliais|linijomis)|mano žvilganti užrašinė$'
        . '|^knygos skirtukas|\bkortelės\b|^dovana „|^skaitinių dienoraštis|\bkalendorius 20\d\d$|spalvinimo plakatas$/iu';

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
        $data = json_decode($body, true);
        $raw = is_array($data) ? ($data['products'] ?? null) : null;
        if (!is_array($raw)) {
            return [
                'products' => [],
                'total' => null,
            ];
        }

        $products = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $handle = $item['handle'] ?? null;
            if (!is_string($handle) || $handle === '') {
                continue;
            }

            $variants = is_array($item['variants'] ?? null) ? $item['variants'] : [];
            $variant = is_array($variants[0] ?? null) ? $variants[0] : [];

            $tags = self::tagList($item['tags'] ?? null);
            $properties = $tags === [] ? [] : [
                'shopify_tags' => $tags,
            ];

            $title = self::unescape($item['title'] ?? null);
            $sku = self::trimmedOrNull($variant['sku'] ?? null);

            $products[] = [
                'url' => self::BASE_URL . '/products/' . $handle,
                'title' => $title,
                'author' => self::vendorToAuthor($item['vendor'] ?? null),
                'price' => self::stringOrNull($variant['price'] ?? null),
                'price_original' => self::stringOrNull($variant['compare_at_price'] ?? null),
                'in_stock' => in_array(true, array_map(boolval(...), array_column($variants, 'available')), true),
                'sku' => $sku,
                'image_url' => self::firstImageSrc($item['images'] ?? null),
                'type' => self::isGoods($title, $sku)
                    ? 'non_book'
                    : self::bookTypeFromShopify($item['product_type'] ?? null, $item['tags'] ?? null),
                'categories' => [],
                'properties' => $properties === [] ? null : $properties,
            ];
        }

        return [
            'products' => $products,
            'total' => null,
        ];
    }

    /**
     * @return ParsedItem
     */
    public static function parseProductPage(string $html): array
    {
        // One invalid byte would make every /u pattern below match nothing.
        $html = mb_scrub($html, 'UTF-8');
        $data = [
            'title' => null,
            'description' => null,
            'price' => null,
            'price_original' => null,
            'in_stock' => null,
            'isbn' => null,
            'sku' => null,
            'publisher' => null,
            'image_url' => null,
            'categories' => [],
            'year' => null,
            'pages' => null,
            'author' => null,
            'cover_type' => null,
            'format' => null,
            'duration' => null,
            'narrator' => null,
            'translator' => null,
            'schema_types' => [],
            'is_book_product' => null,
            'book_score' => null,
            'book_score_reasons' => [],
            'type' => 'book',
            'planned_availability_date' => null,
            'rating' => null,
            'review_count' => null,
        ];

        $schemaTypes = [];
        preg_match_all(
            '/<script type="application\/ld\+json">\s*(.*?)\s*<\/script>/us',
            $html,
            $blocks,
        );

        $entries = [];
        foreach ($blocks[1] as $block) {
            $cleaned = preg_replace('/[\x00-\x1f]+/', ' ', $block) ?? '';
            $decoded = json_decode($cleaned, true);
            if (is_array($decoded)) {
                $entries = [...$entries, ...(array_is_list($decoded) ? $decoded : [$decoded])];
            }
        }

        foreach ($entries as $ld) {
            if (!is_array($ld)) {
                continue;
            }

            $ldTypes = self::stringList($ld['@type'] ?? null);
            $schemaTypes = [...$schemaTypes, ...$ldTypes];

            if (!in_array('Product', $ldTypes, true) && !in_array('Book', $ldTypes, true)) {
                continue;
            }

            $data['title'] ??= self::unescape($ld['name'] ?? null);
            $data['description'] ??= self::unescape($ld['description'] ?? null);

            $brand = $ld['brand'] ?? null;
            if (is_array($brand) && $data['author'] === null) {
                $data['author'] = self::vendorToAuthor($brand['name'] ?? null);
            }

            if ($data['image_url'] === null) {
                $image = $ld['image'] ?? null;
                if (is_string($image)) {
                    $data['image_url'] = $image;
                } elseif (is_array($image) && is_string($image[0] ?? null)) {
                    $data['image_url'] = $image[0];
                }
            }

            $offersRaw = $ld['offers'] ?? null;
            $offers = [];
            if (is_array($offersRaw)) {
                $offers = array_filter(array_is_list($offersRaw) ? $offersRaw : [$offersRaw], is_array(...));
            }
            $offer = array_first($offers) ?? [];
            if ($offer !== []) {
                $data['price'] ??= self::stringOrNull($offer['price'] ?? null);
                $availability = array_filter(array_column($offers, 'availability'), is_string(...));
                if ($availability !== []) {
                    $data['in_stock'] ??= array_any(
                        $availability,
                        static fn (string $a): bool => str_contains($a, 'InStock'),
                    );
                }
                $data['sku'] ??= self::trimmedOrNull($offer['sku'] ?? null);
            }

            if ($data['isbn'] === null) {
                $gtin = self::stringOrNull($ld['gtin13'] ?? null)
                    ?? self::stringOrNull($ld['isbn'] ?? null);
                if ($gtin !== null) {
                    $data['isbn'] = $gtin;
                }
            }
        }

        $specs = self::parseSpecs($html);

        $data['isbn'] ??= self::stringOrNull($specs['ISBN kodas'] ?? null);
        $data['isbn'] ??= self::stringOrNull($specs['EAN kodas'] ?? null);
        $data['sku'] ??= self::stringOrNull($specs['SKU'] ?? null);
        if (isset($specs['Puslapių skaičius'])) {
            $data['pages'] = self::intOrNull($specs['Puslapių skaičius']);
        }
        if (isset($specs['Viršelio tipas'])) {
            $data['cover_type'] = self::stringOrNull($specs['Viršelio tipas']);
        }
        if (isset($specs['Vertėjas'])) {
            $data['translator'] = self::stringOrNull($specs['Vertėjas']);
        }
        if (isset($specs['Leidimo metai'])) {
            $data['year'] = self::yearFromLabel($specs['Leidimo metai']);
        }

        $titleLower = is_string($data['title']) ? mb_strtolower($data['title'], 'UTF-8') : '';
        $isEbook = str_contains($titleLower, 'e.knyga') || str_contains($titleLower, 'epub');

        if ($isEbook) {
            $data['format'] = 'ebook';
        } elseif (is_string($data['cover_type'])) {
            $data['format'] = CoverType::toFormat($data['cover_type']);
        } elseif ($data['pages'] !== null) {
            $data['format'] = 'book';
        }

        $schemaTypes = array_unique($schemaTypes);
        sort($schemaTypes);
        $data['schema_types'] = $schemaTypes;

        $classification = BookClassifier::classify($data);
        if ($classification['is_book_product'] && self::isGoods($data['title'], $data['sku'])) {
            // A record has a performer and a year, which scores like an author and book metadata.
            $classification['is_book_product'] = false;
            $classification['reasons'][] = [
                'key' => 'blocked_goods',
                'points' => 0,
            ];
        }
        $data['is_book_product'] = $classification['is_book_product'];
        $data['book_score'] = $classification['score'];
        $data['book_score_reasons'] = $classification['reasons'];

        if ($isEbook && $classification['is_book_product']) {
            $data['type'] = 'ebook';
        } elseif ($classification['is_book_product']) {
            $data['type'] = 'book';
        } else {
            $data['type'] = 'non_book';
        }

        return $data;
    }

    public static function bookTypeFromShopify(mixed $productType, mixed $tags): string
    {
        $type = is_string($productType) ? strtoupper(trim($productType)) : '';
        $tagSet = array_map(strtoupper(...), self::tagList($tags));

        if ($type === 'EPUB' || array_intersect(self::EBOOK_MARKERS, $tagSet) !== []) {
            return 'ebook';
        }
        if (in_array($type, self::AUDIO_TYPES, true) || in_array('MP3', $tagSet, true)) {
            return 'audio';
        }
        foreach ([$type, ...$tagSet] as $label) {
            $folded = self::foldAscii($label);
            foreach (self::NON_BOOK_MARKERS as $marker) {
                if (str_contains($folded, $marker)) {
                    return 'non_book';
                }
            }
        }

        return 'book';
    }

    public static function vendorToAuthor(mixed $vendor): ?string
    {
        if (!is_string($vendor)) {
            return null;
        }
        $cleaned = trim($vendor);
        if ($cleaned === '') {
            return null;
        }

        return in_array(mb_strtolower($cleaned, 'UTF-8'), self::PLACEHOLDER_VENDORS, true)
            ? null
            : $cleaned;
    }

    private static function isGoods(mixed $title, ?string $sku): bool
    {
        return preg_match(self::GOODS_SKU, $sku ?? '') === 1
            || (is_string($title) && preg_match(self::GOODS_TITLE, trim($title)) === 1);
    }

    /**
     * @return array<string, string>
     */
    private static function parseSpecs(string $html): array
    {
        if (preg_match(
            '/<div[^>]*class="[^"]*product-full-width__description-specs[^"]*"[^>]*>\K.*?(?=<\/div>)/s',
            $html,
            $block,
        ) !== 1) {
            return [];
        }

        preg_match_all(
            '/<span class="product-full-width__description-specs-name">\s*'
            . '([^<]+?)\s*<\/span>\s*([^<]*?)<\/p>/u',
            $block[0],
            $pairs,
            PREG_SET_ORDER,
        );

        $specs = [];
        foreach ($pairs as $pair) {
            $label = trim(rtrim(trim($pair[1]), ':'));
            $specs[$label] = trim(html_entity_decode($pair[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return $specs;
    }

    private static function foldAscii(string $value): string
    {
        $lower = mb_strtolower($value, 'UTF-8');

        return strtr($lower, [
            'ą' => 'a',
            'č' => 'c',
            'ę' => 'e',
            'ė' => 'e',
            'į' => 'i',
            'š' => 's',
            'ų' => 'u',
            'ū' => 'u',
            'ž' => 'z',
        ]);
    }

    /**
     * @return list<string>
     */
    private static function tagList(mixed $tags): array
    {
        if (is_array($tags)) {
            $items = array_filter($tags, is_string(...));
        } elseif (is_string($tags) && $tags !== '') {
            $items = array_map(trim(...), explode(',', $tags));
        } else {
            return [];
        }

        return array_values(array_filter($items, static fn (string $t): bool => $t !== ''));
    }

    private static function yearFromLabel(string $value): ?int
    {
        return preg_match('/^\s*\d{4}/', $value, $m) === 1 ? (int) $m[0] : null;
    }

    private static function firstImageSrc(mixed $images): ?string
    {
        $first = is_array($images) ? ($images[0] ?? null) : null;

        return is_array($first) && is_string($first['src'] ?? null) ? $first['src'] : null;
    }

    private static function unescape(mixed $value): mixed
    {
        return is_string($value)
            ? html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : $value;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value === '' ? null : $value;
        }

        return is_int($value) || is_float($value) ? (string) $value : null;
    }

    private static function trimmedOrNull(mixed $value): ?string
    {
        return self::stringOrNull(trim(self::stringOrNull($value) ?? ''));
    }

    private static function intOrNull(string $value): ?int
    {
        return preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : null;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }
        if (!is_array($value)) {
            return [];
        }

        $strings = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $strings[] = $item;
            }
        }

        return $strings;
    }
}
