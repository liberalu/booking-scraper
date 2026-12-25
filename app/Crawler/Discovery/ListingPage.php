<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use App\Books\BookClassifier;
use App\Crawler\CrawlerContext;
use App\Crawler\CrawlerTypes;
use App\Crawler\CrawlItem;
use App\Discovery\UrlSource;
use App\Issues\CrawlerIssueType;
use Generator;
use RoachPHP\Http\Response;
use RoachPHP\Spider\ParseResult;

/**
 * What every strategy does with a page that lists products.
 *
 * @phpstan-import-type ParsedItem from CrawlerTypes
 */
final readonly class ListingPage
{
    /**
     * The request option that says which page a request asks for.
     */
    public const string NUMBER_OPTION = 'page';

    public function __construct(
        private DiscoverOptions $options,
        private CrawlerContext $crawler,
    ) {
    }

    public static function number(Response $response): int
    {
        $page = $response->getRequest()->getOptions()[self::NUMBER_OPTION] ?? null;

        return is_int($page) ? $page : 1;
    }

    /**
     * An empty later page is the end of the list; an empty first one means the shop or its markup changed.
     */
    public function reportEmpty(Response $response): void
    {
        if (self::number($response) !== 1) {
            return;
        }

        $this->crawler->issues()->add(
            CrawlerIssueType::DiscoverEmptyFirstPage,
            'url',
            $response->getRequest()->getUri(),
            'page 1 returned 0 products (len=' . strlen($response->getBody()) . ')',
        );
    }

    /**
     * Each product's URL, and the book itself when the listing already shows enough of it.
     *
     * @param  list<ParsedItem>  $products
     * @return Generator<mixed, ParseResult, mixed, mixed>
     */
    public function emit(array $products): Generator
    {
        foreach ($products as $product) {
            $url = $product['url'] ?? null;
            if (!is_string($url) || $url === '') {
                continue;
            }
            if (!str_starts_with($url, 'http')) {
                $url = $this->options->baseUrl . $url;
            }
            if (!$this->options->includesUrl($url)) {
                $this->crawler->incrementFiltered();

                continue;
            }

            yield ParseResult::item(CrawlItem::url($url, UrlSource::Category));

            if ($this->describesABook($product)) {
                yield ParseResult::item(CrawlItem::book($url, ListingBook::fields($product)));
            }
        }
    }

    /**
     * @param ParsedItem $product
     */
    private function describesABook(array $product): bool
    {
        return ($product['is_book_product'] ?? null) !== false
            && ($product['title'] ?? null) !== null
            && ($product['price'] ?? null) !== null
            && !BookClassifier::rejectsListing($product);
    }
}
