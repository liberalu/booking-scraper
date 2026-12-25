<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use App\Books\BookClassifier;
use App\Crawler\CrawlerContext;
use App\Crawler\CrawlItem;
use App\Discovery\UrlSource;
use App\DTO\ParsedProduct;
use App\Issues\CrawlerIssueType;
use Generator;
use RoachPHP\Http\Response;
use RoachPHP\Spider\ParseResult;

/**
 * What every strategy does with a page that lists products.
 *
 * @phpstan-import-type Payload from CrawlItem
 */
final readonly class ListingPage
{
    /**
     * The request option that says which page a request asks for.
     */
    public const string NUMBER_OPTION = 'page';

    private const string SOLD_OUT_LABEL = 'Išparduota';

    /**
     * @param bool $isPriceTrusted false when the listing states a price that is not the one asked for
     * @param bool $acceptsSoldOut a sold-out book is saved although it has no price
     */
    public function __construct(
        private DiscoverOptions $options,
        private CrawlerContext $crawler,
        private bool $isPriceTrusted = true,
        private bool $acceptsSoldOut = false,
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
        $this->reportEmptyPage(self::number($response), $response->getRequest()->getUri(), $response->getBody());
    }

    public function reportEmptyPage(int $page, string $url, string $body): void
    {
        if ($page !== 1) {
            return;
        }

        $this->crawler->issues()->add(
            CrawlerIssueType::DiscoverEmptyFirstPage,
            'url',
            $url,
            'page 1 returned 0 products (len=' . strlen($body) . ')',
        );
    }

    /**
     * Each product's URL, and the book itself when the listing already shows enough of it.
     *
     * @param  list<ParsedProduct>  $products
     * @return Generator<int, Payload>
     */
    public function items(array $products): Generator
    {
        foreach ($products as $product) {
            $url = $product->url();
            if ($url === null) {
                continue;
            }
            if (!str_starts_with($url, 'http')) {
                $url = $this->options->baseUrl . $url;
            }
            if (!$this->options->includesUrl($url)) {
                $this->crawler->incrementFiltered();

                continue;
            }

            yield CrawlItem::url($url, UrlSource::Category);

            if ($this->describesABook($product)) {
                $book = ListingBook::from($product);
                yield CrawlItem::book($url, $this->isPriceTrusted ? $book : $book->withoutPrice());
            }
        }
    }

    /**
     * @param  list<ParsedProduct>  $products
     * @return Generator<mixed, ParseResult, mixed, mixed>
     */
    public function emit(array $products): Generator
    {
        foreach ($this->items($products) as $item) {
            yield ParseResult::item($item);
        }
    }

    private function describesABook(ParsedProduct $product): bool
    {
        return !$product->isRuledOutAsBook()
            && $product->title() !== null
            && ($product->hasPrice() || ($this->acceptsSoldOut && $this->isSoldOut($product)))
            && !BookClassifier::rejectsListing($product->fields);
    }

    private function isSoldOut(ParsedProduct $product): bool
    {
        return $product->isOutOfStock() && $product->property('availability_text') === self::SOLD_OUT_LABEL;
    }
}
