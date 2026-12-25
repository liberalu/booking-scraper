<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use App\Crawler\CrawlerContext;
use App\Crawler\CrawlItem;
use App\Discovery\IbibliotekaApiUrls;
use App\Discovery\UrlSource;
use App\Parsers\IbibliotekaSearchParser;
use Generator;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\Spider\ParseResult;
use RuntimeException;

final readonly class IbibliotekaDiscoverer implements Discoverer
{
    private ListingPage $listing;

    public function __construct(
        private DiscoverOptions $options,
        CrawlerContext $crawler,
    ) {
        $this->listing = new ListingPage($options, $crawler);
    }

    public function seedRequest(string $url): Request
    {
        return $this->request($url, 1);
    }

    public function parse(Response $response): Generator
    {
        $parser = $this->options->parser();
        if (!is_a($parser, IbibliotekaSearchParser::class, true)) {
            throw new RuntimeException("Parser {$parser} does not support iBiblioteka discovery.");
        }
        $products = $parser::parseSearchResponse($response->getBody())['products'];
        if ($products === []) {
            $this->listing->reportEmpty($response);

            return;
        }

        foreach ($products as $product) {
            $url = $product['url'] ?? null;
            if (is_string($url) && $url !== '') {
                yield ParseResult::item(CrawlItem::url($url, UrlSource::Category));
            }
        }

        // Every remaining page is asked for here, so one failed page costs only itself.
        $followUps = IbibliotekaApiUrls::followUps($response->getRequest()->getUri(), $this->totalHits($response));
        foreach ($followUps as $url) {
            [$offset, $pageSize] = IbibliotekaApiUrls::parseParams($url);
            $page = intdiv($offset, $pageSize) + 1;
            if ($this->options->allowsPage($page)) {
                yield ParseResult::fromValue($this->request($url, $page));
            }
        }
    }

    private function totalHits(Response $response): int
    {
        $data = json_decode($response->getBody(), true);

        return is_array($data) && is_int($data['totalHits'] ?? null) ? $data['totalHits'] : 0;
    }

    private function request(string $url, int $page): Request
    {
        $post = IbibliotekaApiUrls::postRequest($url);

        return new Request($post['method'], $url, $this->parse(...), [
            ListingPage::NUMBER_OPTION => $page,
            'body' => $post['body'],
            'headers' => $post['headers'],
        ]);
    }
}
