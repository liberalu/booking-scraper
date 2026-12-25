<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use App\Crawler\CrawlerContext;
use App\Crawler\CrawlItem;
use App\Discovery\UrlSource;
use App\DTO\ParsedProduct;
use App\Support\UrlUtils;
use Generator;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\Spider\ParseResult;

/**
 * Walks the whole site by its internal links.
 */
final readonly class FullCrawlDiscoverer implements Discoverer
{
    private const array FILTERED_PAGE = [
        'book_score_reasons' => [[
            'key' => 'url_pattern_filtered',
            'points' => 0,
        ]],
    ];

    private ListingPage $listing;

    public function __construct(
        private DiscoverOptions $options,
        private CrawlerContext $crawler,
    ) {
        $this->listing = new ListingPage($options, $crawler);
    }

    public function seedRequest(string $url): Request
    {
        return new Request('GET', $url, $this->parse(...), [
            ListingPage::NUMBER_OPTION => 1,
        ]);
    }

    public function parse(Response $response): Generator
    {
        yield from $this->judge($response);

        if ($this->options->maxPages > 0 && $this->crawler->seenCount() >= $this->options->maxPages) {
            return;
        }

        foreach ($this->internalLinks($response) as $link) {
            if (!$this->crawler->remember($link)) {
                continue;
            }
            // A URL classified recently is still walked for its links, but not reported again.
            if (!isset($this->options->stableUrls[UrlUtils::normalize($link)]) && $this->options->includesUrl($link)) {
                yield ParseResult::item(CrawlItem::url($link, UrlSource::FullCrawl));
            }
            yield ParseResult::fromValue($this->seedRequest($link));
        }
    }

    /**
     * @return Generator<mixed, ParseResult, mixed, mixed>
     */
    private function judge(Response $response): Generator
    {
        $url = explode('?', $response->getRequest()->getUri())[0];
        if (!$this->options->includesUrl($url)) {
            yield ParseResult::item(CrawlItem::nonProduct($url, new ParsedProduct(self::FILTERED_PAGE)));

            return;
        }

        $parsed = $this->options->parser()::parseProductPage($response->getBody());
        if (!$parsed->isBook() && $parsed->title() === null) {
            yield ParseResult::item(CrawlItem::nonProduct($url, $parsed));

            return;
        }

        yield from $this->listing->emit([new ParsedProduct([
            'url' => $url,
        ] + $parsed->fields)]);
    }

    /**
     * @return list<string>
     */
    private function internalLinks(Response $response): array
    {
        $baseUrl = rtrim($this->options->baseUrl, '/');
        $links = [];
        foreach ($response->filter('a')->links() as $link) {
            $href = $link->getUri();
            if ($baseUrl === '' || str_starts_with($href, $baseUrl)) {
                $links[explode('#', $href)[0]] = true;
            }
        }

        return array_keys($links);
    }
}
