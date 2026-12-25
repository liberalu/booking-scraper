<?php

declare(strict_types=1);

namespace App\Parsers\Jotema;

use App\Books\BookClassifier;
use App\Crawler\CrawlerTypes;
use App\Parsers\DiscoveryParser;
use App\Parsers\ProductParser;
use App\Parsers\StatesOriginalPrice;
use App\Support\CoverType;
use App\Support\Isbn;
use Symfony\Component\DomCrawler\Crawler;

/**
 * CMS Made Simple. A book the publisher no longer sells keeps its page but has no price or cart button.
 *
 * @phpstan-import-type ParsedItem from CrawlerTypes
 */
final class Parser implements DiscoveryParser, ProductParser, StatesOriginalPrice
{
    private const string BASE_URL = 'https://www.jotema.lt';
    private const string PUBLISHER = 'Jotema';
    private const int PAGE_SIZE = 12;

    /**
     * Breadcrumb links that say nothing about the book.
     */
    private const array GROUPING_CATEGORIES = ['Titulinis', 'Knygos', 'Naujos knygos', 'Numatome išleisti'];

    /**
     * @return list<string>
     */
    public static function parseSitemapUrls(string $content, ?callable $fetchChild = null): array
    {
        return [];
    }

    /**
     * @return array{products: list<ParsedItem>, total: int|null}
     */
    public static function parseCategoryPage(string $content): array
    {
        $page = new Crawler($content);

        $products = $page->filter('.block-books .item')->each(static function (Crawler $card): array {
            $link = $card->filter('a.book-title');
            [$price, $original] = self::prices($card->filter('.price'));

            return [
                // From page 2 on the links carry the listing's page number.
                'url' => explode('?', $link->count() > 0 ? (string) $link->attr('href') : '')[0],
                'title' => self::text($link),
                'author' => self::text($card->filter('.book-author')),
                'price' => $price,
                'price_original' => $original,
                'in_stock' => $price !== null,
                'publisher' => self::PUBLISHER,
                // Without a type a card this sparse is classified as not a book.
                'type' => 'book',
            ];
        });

        preg_match_all('/[?&]cntnt01page=(\d+)">\d+</', $content, $pages);
        $lastPage = max([0, ...array_map(intval(...), $pages[1])]);

        return [
            'products' => array_values(array_filter($products, static fn (array $product): bool => $product['url'] !== '')),
            'total' => $lastPage > 0 ? $lastPage * self::PAGE_SIZE : null,
        ];
    }

    /**
     * @return ParsedItem
     */
    public static function parseProductPage(string $content): array
    {
        $page = new Crawler($content);
        $book = $page->filter('.book_data');
        // "Iš anglų kalbos vertė X<br>15x22x3 cm, 336 p., kietas viršelis,<br>Jotema, 2014 m.<div>ISBN …</div>"
        $specs = $book->filter('.desc');
        $lines = $specs->count() > 0 ? self::lines($specs->html()) : [];
        $text = implode("\n", $lines);
        [$price, $original] = self::prices($book->filter('.controls .price'));
        $cover = $page->filter('.book_cover a.fancy');
        $description = $book->filter('.block-tabs .collapsable');

        $data = [
            'title' => self::text($book->filter('h1')),
            'author' => self::text($book->filter('.author')),
            'description' => $description->count() > 0 ? trim($description->html()) : null,
            'price' => $price,
            'price_original' => $original,
            'in_stock' => $price !== null,
            // The shop misprints the prefix of some books as 987; the check digit confirms 978.
            'isbn' => Isbn::firstIn(str_replace('987-', '978-', $text)),
            'publisher' => self::PUBLISHER,
            'image_url' => $cover->count() > 0 ? self::BASE_URL . $cover->attr('href') : null,
            'categories' => array_values(array_diff(
                $page->filter('.s-menu-nav li a')->each(static fn (Crawler $link): string => trim($link->text())),
                self::GROUPING_CATEGORIES,
            )),
            'year' => self::number('/\b((?:19|20)\d{2})\s*m\./u', $text),
            'pages' => self::number('/\b(\d+)\s*p\./u', $text),
            'cover_type' => self::match('/([\p{L}]+)\s+viršel/u', $text),
            'format' => CoverType::toFormat(self::match('/([\p{L}]+)\s+viršel/u', $text)),
            'translator' => self::match('/\bvertė\s+([^\n]+)/u', $text),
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
     * @return array{string|null, string|null} the price asked now and the one struck through
     */
    private static function prices(Crawler $price): array
    {
        preg_match_all('/(\d+),(\d{2})\s*€/u', self::text($price) ?? '', $amounts, PREG_SET_ORDER);
        $values = array_map(static fn (array $amount): string => $amount[1] . '.' . $amount[2], $amounts);

        return [array_last($values), count($values) > 1 ? $values[0] : null];
    }

    /**
     * @return list<string>
     */
    private static function lines(string $html): array
    {
        $text = strip_tags((string) preg_replace('~<br\s*/?>|</?div>~', "\n", $html));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return array_values(array_filter(
            array_map(trim(...), explode("\n", $text)),
            static fn (string $line): bool => $line !== '',
        ));
    }

    private static function match(string $pattern, string $text): ?string
    {
        return preg_match($pattern, $text, $match) === 1 ? trim($match[1]) : null;
    }

    private static function number(string $pattern, string $text): ?int
    {
        $match = self::match($pattern, $text);

        return $match === null ? null : (int) $match;
    }

    private static function text(Crawler $node): ?string
    {
        $text = $node->count() > 0 ? trim($node->text()) : '';

        return $text === '' ? null : $text;
    }
}
