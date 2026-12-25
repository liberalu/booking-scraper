<?php

declare(strict_types=1);

namespace App\Parsers\Kitosknygos;

use App\Books\BookClassifier;
use App\Crawler\CrawlerTypes;
use App\Parsers\DiscoveryParser;
use App\Parsers\ProductParser;
use App\Support\CoverType;
use App\Support\Isbn;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The publisher's eZ Publish catalogue. It shows no prices and sells nothing itself: "buy" links lead to
 * knygynas.biz. Books are therefore never in stock here, which also keeps them out of the price checks.
 *
 * @phpstan-import-type ParsedItem from CrawlerTypes
 */
final class Parser implements DiscoveryParser, ProductParser
{
    private const string BASE_URL = 'https://www.kitosknygos.lt';
    private const string PUBLISHER = 'Kitos knygos';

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
        $links = (new Crawler($content))->filter('.content-view-children p.pavadinimas a');

        return [
            'products' => $links->each(static fn (Crawler $link): array => [
                'url' => self::BASE_URL . $link->attr('href'),
                'title' => trim($link->text()),
                'price' => null,
                'in_stock' => false,
            ]),
            'total' => null,
        ];
    }

    /**
     * @return ParsedItem
     */
    public static function parseProductPage(string $content): array
    {
        $book = (new Crawler($content))->filter('.knyga');
        // "romanas / 2007 m. / ISBN 978-… / 144 psl. / minkštais viršeliais / iš rusų kalbos vertė X"
        $specs = self::text($book->filter('p.duomenys')) ?? '';
        $parts = array_map(trim(...), explode('/', $specs));

        $genre = preg_match('/\d/', $parts[0]) === 1 ? '' : $parts[0];
        $coverType = array_find($parts, static fn (string $part): bool => preg_match('/viršel/iu', $part) === 1);
        $image = $book->filter('.virselis img');
        $description = $book->filter('.anotacija');

        $votes = self::number('/(\d+)/', self::text($book->filter('[id^=ezsr_total_]')) ?? '');
        $rating = self::text($book->filter('.ezsr-average-rating'));

        $data = [
            'title' => self::text($book->filter('p.pavadinimas')),
            'author' => self::text($book->filter('p.autorius')),
            'description' => $description->count() > 0 ? trim($description->html()) : null,
            'price' => null,
            'price_original' => null,
            'in_stock' => false,
            // The printed book's ISBN comes before the e-book's.
            'isbn' => Isbn::firstIn($specs),
            'publisher' => self::PUBLISHER,
            'image_url' => $image->count() > 0 ? self::BASE_URL . $image->attr('src') : null,
            'categories' => $genre === '' ? [] : [$genre],
            'year' => self::number('~(?:^|/)\s*((?:19|20)\d{2})\s*(?:m\.)?\s*(?:/|$)~u', $specs),
            'pages' => self::number('/\b(\d+)\s*psl/u', $specs),
            'cover_type' => $coverType,
            'format' => CoverType::toFormat($coverType),
            'translator' => self::match('~\bvertė\s+([^/,]+)~u', $specs),
            // An unrated book shows an average of 0.
            'rating' => $votes > 0 ? $rating : null,
            'review_count' => $votes,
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
