<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use App\Crawler\CrawlerContext;
use App\Discovery\LupaSearchUrls;
use App\Parsers\LupaSearchParser;
use Generator;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\Spider\ParseResult;
use RuntimeException;

final readonly class LupaSearchDiscoverer implements Discoverer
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

    /**
     * The first page knows the total and asks for all the others.
     */
    public function parse(Response $response): Generator
    {
        $parser = $this->options->parser();
        if (!is_a($parser, LupaSearchParser::class, true)) {
            throw new RuntimeException("Parser {$parser} does not support LupaSearch discovery.");
        }
        ['products' => $products, 'total' => $total] = $parser::parseLupasearchResponse($response->getBody());
        if ($products === []) {
            $this->listing->reportEmpty($response);

            return;
        }

        yield from $this->listing->emit($products);

        $url = $response->getRequest()->getUri();
        [$offset, $limit] = LupaSearchUrls::parseOffsets($url);
        if ($offset !== 0 || $limit <= 0) {
            return;
        }

        $page = 2;
        for ($next = $limit; $next < $total && $this->options->allowsPage($page); $next += $limit) {
            yield ParseResult::fromValue($this->request(LupaSearchUrls::advance($url, $next), $page));
            $page++;
        }
    }

    private function request(string $url, int $page): Request
    {
        $post = LupaSearchUrls::postRequest($url);

        return new Request($post['method'], $url, $this->parse(...), [
            ListingPage::NUMBER_OPTION => $page,
            'body' => $post['body'],
            'headers' => $post['headers'],
        ]);
    }
}
