<?php

declare(strict_types=1);

namespace App\Parsers\Patogupirkti;

use App\DTO\ParsedListing;
use App\DTO\ParsedProduct;
use App\Parsers\DiscoveryParser;
use App\Parsers\ProductParser;
use App\Support\BookClassifier;
use App\Support\CoverType;
use App\Support\Isbn;
use DOMDocument;
use DOMElement;
use DOMXPath;

final class Parser implements DiscoveryParser, ProductParser
{
    private const string SITEMAP_NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    private const string CARD_OPEN = '/<div\s+class="product"[^>]*>/i';
    private const string CARD_LINK = '/href="(https?:\/\/www\.patogupirkti\.lt\/knyga\/[^"]+\.html)"/i';
    private const string CARD_TITLE = '/<h5\b[^>]*>\s*<a\b[^>]*>(.*?)<\/a>\s*<\/h5>/si';
    private const string CARD_TRACKING_ID = '/trackProductClick\(\s*product_tracking_data_(\d+)\b/';
    private const string TRACKING_DATA = '/var\s+product_tracking_data_(\d+)\s*=\s*(\{.*?\})\s*;/s';
    private const string PRICE_VALUE = '/([\d ]+[.,]\d+)\s*(?:<[^>]+>)?\s*€/u';
    private const string NEW_PRICE = '/<div\s+class="new-price"[^>]*>(.*?)<\/div>/si';
    private const string OLD_PRICE = '/<strong[^>]*\bclass="[^"]*\bold-price\b[^"]*"[^>]*>(.*?)<\/strong>/si';
    private const string REGULAR_PRICE = '/<div\s+class="pp-price__regular"[^>]*>(.*?)<\/div>/si';
    private const string SOLD_OUT = '/<div\s+class="price-wrapper"[^>]*>\s*<p\b[^>]*>\s*Išparduota\s*<\/p>/iu';
    private const string STOCK = '/<div\s+class="(instock|outstock)\s+stock-status\b[^"]*"[^>]*>(.*?)<\/div>/si';
    private const string IN_STOCK = '/(?:^|\/)InStock$/i';
    private const string NOT_FOR_SALE = '/neparduodama/i';
    private const string SPEC_ROW = '/<td\s+class="title"[^>]*>\s*([^<]+?)\s*:?\s*<\/td>\s*'
        . '<td\s+class="value"[^>]*>(.*?)<\/td>/si';
    private const string BREADCRUMB = '/itemprop=["\']itemListElement["\'][^>]*>.*?'
        . 'itemprop=["\']name["\'][^>]*>\s*([^<]+?)\s*</si';
    private const string BREADCRUMB_ROOT = 'pirmas';

    /**
     * @param  (callable(string): string)|null  $fetchChild
     * @return list<string>
     */
    public static function parseSitemapUrls(string $xml, ?callable $fetchChild = null): array
    {
        $doc = self::loadXml($xml);
        if (!$doc instanceof DOMDocument) {
            return [];
        }

        $root = $doc->documentElement;
        if (!$root instanceof DOMElement) {
            return [];
        }

        if (str_ends_with($root->tagName, 'sitemapindex')) {
            if ($fetchChild === null) {
                return [];
            }

            $urls = [];
            $xpath = new DOMXPath($doc);
            $xpath->registerNamespace('s', self::SITEMAP_NS);
            $nodes = $xpath->query('//s:sitemap/s:loc');
            if ($nodes === false) {
                return [];
            }

            foreach ($nodes as $node) {
                $loc = trim($node->nodeValue ?? '');
                if ($loc === '' || !str_contains($loc, 'sitemap_product')) {
                    continue;
                }
                $urls = [...$urls, ...self::parseUrlset($fetchChild($loc))];
            }

            return $urls;
        }

        return self::parseUrlset($xml);
    }

    public static function parseCategoryPage(string $html): ParsedListing
    {
        $products = [];
        $seen = [];
        $trackingById = [];
        preg_match_all(self::TRACKING_DATA, $html, $trackingRecords, PREG_SET_ORDER);
        foreach ($trackingRecords as $record) {
            $trackingById[$record[1]] ??= $record[2];
        }

        foreach (self::splitCards($html) as $card) {
            preg_match(self::TRACKING_DATA, $card, $tracking);
            if (preg_match(self::CARD_TRACKING_ID, $card, $reference) === 1) {
                $magentoId = $reference[1];
                $trackingJson = ($tracking[1] ?? null) === $magentoId
                    ? $tracking[2]
                    : ($trackingById[$magentoId] ?? '');
            } elseif ($tracking !== []) {
                $magentoId = $tracking[1];
                $trackingJson = $tracking[2];
            } else {
                continue;
            }
            $data = json_decode($trackingJson, true);
            if (!is_array($data)) {
                $data = [];
            }

            if (preg_match(self::CARD_LINK, $card, $link) !== 1) {
                continue;
            }
            $url = $link[1];
            if (in_array($url, $seen, true)) {
                continue;
            }
            $seen[] = $url;

            $title = self::unescape(self::scalarString($data['name'] ?? null));
            if ($title === null && preg_match(self::CARD_TITLE, $card, $heading) === 1) {
                $title = self::unescape(strip_tags($heading[1]));
            }
            if ($title === null) {
                continue;
            }

            $price = preg_match(self::NEW_PRICE, $card, $new) === 1
                ? self::normalizePrice($new[1])
                : null;
            $priceOriginal = preg_match(self::OLD_PRICE, $card, $old) === 1
                ? self::normalizePrice($old[1])
                : null;
            if ($price === null) {
                $price = $priceOriginal ?? self::trackingPrice(self::scalarString($data['price'] ?? null));
                $priceOriginal = null;
            }

            $regularPrice = self::priceWithoutRegistration($card);
            if ($regularPrice !== null) {
                $price = $regularPrice;
                $priceOriginal = null;
            }

            $properties = [
                'magento_id' => $magentoId,
            ];
            $inStock = preg_match(self::NOT_FOR_SALE, $card) !== 1;
            if (preg_match(self::SOLD_OUT, $card) === 1) {
                $price = null;
                $priceOriginal = null;
                $inStock = false;
                $properties['availability_status'] = 'out_of_stock';
                $properties['availability_text'] = 'Išparduota';
            } elseif (preg_match(self::STOCK, $card, $stock) === 1) {
                $inStock = strtolower($stock[1]) === 'instock';
                $availabilityText = self::unescape(strip_tags($stock[2]));
                $availabilityLabel = mb_strtolower($availabilityText ?? '');
                $properties['availability_status'] = match (true) {
                    str_starts_with($availabilityLabel, 'išsiųsime per') => 'ships_later',
                    str_starts_with($availabilityLabel, 'planuojame turėti') => 'expected',
                    $inStock => 'in_stock',
                    default => 'out_of_stock',
                };
                if ($availabilityText !== null) {
                    $properties['availability_text'] = $availabilityText;
                }
            } elseif (!$inStock) {
                $properties['availability_status'] = 'out_of_stock';
            }
            if (is_string($data['variant'] ?? null) && trim($data['variant']) !== '') {
                $properties['variant_raw'] = trim($data['variant']);
            }

            $category = $data['category'] ?? null;
            $categories = is_string($category) && trim($category) !== ''
                ? [trim($category)]
                : [];

            $products[] = [
                'url' => $url,
                'title' => $title,
                'author' => self::unescape(self::scalarString($data['brand'] ?? null)),
                'price' => $price,
                'price_original' => $priceOriginal,
                ...($regularPrice !== null && $price !== null ? [
                    'price_without_registration' => $regularPrice,
                ] : []),
                'in_stock' => $inStock,
                'categories' => $categories,
                'properties' => $properties,
            ];
        }

        return ParsedListing::of($products);
    }

    public static function parseProductPage(string $html): ParsedProduct
    {
        $data = [
            'title' => self::pageTitle($html),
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

        if (preg_match(self::TRACKING_DATA, $html, $tracking) === 1) {
            $data['sku'] = $tracking[1];
        }

        $author = self::itempropText($html, 'author');
        if ($author !== null) {
            $data['author'] = $author;
        }
        $description = self::itempropText($html, 'description')
            ?? self::metaContent($html, 'og:description');
        if ($description !== null) {
            $data['description'] = $description;
        }
        $data['year'] = self::intOrNull(self::itempropText($html, 'copyrightYear'));
        $data['pages'] = self::intOrNull(self::itempropText($html, 'numberOfPages'));

        $isbnRaw = self::itempropText($html, 'isbn');
        if ($isbnRaw !== null) {
            $normalized = self::bookIsbn($isbnRaw);
            if (Isbn::isValid($normalized)) {
                $data['isbn'] = $normalized;
            }
        }

        $priceRaw = self::itempropText($html, 'price');
        if ($priceRaw !== null) {

            $data['price'] = self::normalizePrice($priceRaw . ' €') ?? $priceRaw;
        }

        $availability = self::itempropText($html, 'availability')
            ?? self::itempropAttribute($html, 'availability');
        if ($availability !== null) {
            $data['in_stock'] = preg_match(self::IN_STOCK, $availability) === 1;
        } elseif (preg_match(self::NOT_FOR_SALE, $html) === 1) {

            $data['in_stock'] = false;
        }

        $image = self::metaContent($html, 'og:image');
        if ($image !== null) {
            $data['image_url'] = $image;
        }

        $spec = self::extractSpecTable($html);

        if ($data['author'] === null && ($spec['Autorius'] ?? '') !== '') {
            $data['author'] = $spec['Autorius'];
        }
        $publisher = $spec['Leidėjas'] ?? '';
        if ($publisher === '') {
            $publisher = $spec['Leidykla'] ?? '';
        }
        if ($publisher !== '') {
            $data['publisher'] = $publisher;
        }
        $data['year'] ??= self::intOrNull($spec['Išleidimo metai'] ?? null);
        $data['pages'] ??= self::intOrNull($spec['Knygos puslapių skaičius'] ?? null);

        if ($data['isbn'] === null && ($spec['ISBN ar kodas'] ?? '') !== '') {
            $normalized = self::bookIsbn($spec['ISBN ar kodas']);
            if (Isbn::isValid($normalized)) {
                $data['isbn'] = $normalized;
            }
        }
        if (isset($spec['Formatas'])) {
            $data['cover_type'] = $spec['Formatas'];
            $data['format'] = CoverType::toFormat($spec['Formatas']);
        }
        if (isset($spec['Vertėjas'])) {
            $data['translator'] = $spec['Vertėjas'];
        }

        $properties = [];
        if (isset($spec['Pavadinimas originalo kalba'])) {
            $properties['original_title'] = $spec['Pavadinimas originalo kalba'];
        }
        if (isset($spec['Iš kokios kalbos versta'])) {
            $properties['source_language'] = $spec['Iš kokios kalbos versta'];
        }
        if ($properties !== []) {
            $data['properties'] = $properties;
        }

        $categories = self::extractCategories($html);
        $genre = $spec['Žanras'] ?? null;
        if ($genre !== null && !in_array($genre, $categories, true)) {
            $categories[] = $genre;
        }
        $data['categories'] = $categories;

        $classification = BookClassifier::classify($data);
        $data['is_book_product'] = $classification['is_book_product'];
        $data['book_score'] = $classification['score'];
        $data['book_score_reasons'] = $classification['reasons'];
        $data['type'] = BookClassifier::inferType($data);

        return new ParsedProduct($data);
    }

    /**
     * A damaged copy has the book's ISBN with "-BR" after it.
     */
    private static function bookIsbn(string $raw): string
    {
        return preg_replace('/-?BR$/D', '', Isbn::normalize($raw)) ?? '';
    }

    private static function pageTitle(string $html): ?string
    {
        if (preg_match('/<h1[^>]*>\s*([^<]+?)\s*<\/h1>/i', $html, $h1) === 1) {
            return self::unescape($h1[1]);
        }

        $ogTitle = self::metaContent($html, 'og:title');
        if ($ogTitle === null) {
            return null;
        }
        $ogTitle = preg_replace('/\s*\|\s*Patogupirkti\.lt\s*$/u', '', $ogTitle) ?? $ogTitle;

        return preg_replace('/\s+-\s+[^-]+$/u', '', $ogTitle) ?? $ogTitle;
    }

    /**
     * @return list<string>
     */
    private static function parseUrlset(string $xml): array
    {
        $doc = self::loadXml($xml);
        if (!$doc instanceof DOMDocument) {
            return [];
        }
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('s', self::SITEMAP_NS);

        $urls = [];
        $nodes = $xpath->query('//s:loc');
        if ($nodes === false) {
            return [];
        }

        foreach ($nodes as $node) {
            $url = trim($node->nodeValue ?? '');
            if ($url !== '') {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    /**
     * @return list<string>
     */
    private static function splitCards(string $html): array
    {
        $parts = preg_split(self::CARD_OPEN, $html);
        if ($parts === false) {
            return [];
        }

        return array_slice($parts, 1);
    }

    private static function itempropText(string $html, string $prop): ?string
    {
        $pattern = sprintf(
            '/itemprop=["\'][^"\']*\b%s\b[^"\']*["\'][^>]*>\s*([^<]*)/i',
            $prop,
        );

        return preg_match($pattern, $html, $m) === 1 ? self::unescape($m[1]) : null;
    }

    private static function itempropAttribute(string $html, string $prop): ?string
    {
        $pattern = sprintf(
            '/itemprop=["\'][^"\']*\b%s\b[^"\']*["\'][^>]*(?:content|href)=["\']([^"\']*)["\']/i',
            $prop,
        );

        return preg_match($pattern, $html, $m) === 1 ? self::unescape($m[1]) : null;
    }

    /**
     * @return array<string, string>
     */
    private static function extractSpecTable(string $html): array
    {
        preg_match_all(self::SPEC_ROW, $html, $rows, PREG_SET_ORDER);

        $out = [];
        foreach ($rows as $row) {
            $label = trim(rtrim(self::unescape($row[1]) ?? '', ':'));
            $value = self::unescape(preg_replace('/<[^>]+>/', ' ', $row[2]));
            if ($value !== null) {
                $out[$label] = $value;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function extractCategories(string $html): array
    {
        preg_match_all(self::BREADCRUMB, $html, $matches);

        $names = [];
        foreach ($matches[1] as $raw) {
            $name = self::unescape($raw);
            if ($name !== null) {
                $names[] = $name;
            }
        }

        if (count($names) > 1) {
            array_pop($names);
        }

        return array_values(array_filter(
            $names,
            static fn (string $n): bool => strtolower($n) !== self::BREADCRUMB_ROOT,
        ));
    }

    private static function metaContent(string $html, string $property): ?string
    {
        $pattern = sprintf(
            '/<meta[^>]+property=["\']%s["\'][^>]+content=["\']([^"\']*)["\']/i',
            $property,
        );

        return preg_match($pattern, $html, $m) === 1 ? self::unescape($m[1]) : null;
    }

    /**
     * The tracking data gives a bare number ("15.39"), and 0.00 when the shop has no price.
     */
    private static function trackingPrice(?string $raw): ?string
    {
        $value = str_replace([' ', '€', ','], ['', '', '.'], $raw ?? '');

        return is_numeric($value) && preg_match('/[1-9]/', $value) === 1 ? $value : null;
    }

    private static function priceWithoutRegistration(string $card): ?string
    {
        if (preg_match(self::REGULAR_PRICE, $card, $regular) !== 1) {
            return null;
        }

        $text = self::unescape(strip_tags($regular[1]));

        return $text !== null && str_starts_with($text, 'Be registracijos')
            ? self::normalizePrice($text)
            : null;
    }

    private static function normalizePrice(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (preg_match(self::PRICE_VALUE, $raw, $m) !== 1) {
            return null;
        }
        $value = str_replace([' ', ','], ['', '.'], $m[1]);

        return $value === '' ? null : $value;
    }

    private static function unescape(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $cleaned = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $cleaned = trim(preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned);

        return $cleaned === '' ? null : $cleaned;
    }

    private static function intOrNull(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }

        return preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : null;
    }

    private static function scalarString(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }

        return is_int($value) || is_float($value) ? (string) $value : null;
    }

    private static function loadXml(string $xml): ?DOMDocument
    {

        if ($xml === '') {
            return null;
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($xml);
        libxml_use_internal_errors($previous);

        return $loaded ? $doc : null;
    }
}
