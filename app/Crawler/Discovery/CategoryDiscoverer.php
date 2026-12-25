<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use App\Crawler\CrawlerContext;
use Generator;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\Spider\ParseResult;

final class CategoryDiscoverer implements Discoverer
{
    private const int DEFAULT_PAGE_SIZE = 100;
    private const string PAGE_PARAMETER = '/([?&](?:page|cntnt01page|p)=)\d+/';

    /**
     * eZ Publish counts products, not pages: /knygos/(offset)/20.
     */
    private const string OFFSET_SEGMENT = '~/\(offset\)/\K\d+~';

    private readonly ListingPage $listing;
    private bool $everyPageRequested = false;

    public function __construct(
        private readonly DiscoverOptions $options,
        CrawlerContext $crawler,
    ) {
        $this->listing = new ListingPage($options, $crawler);
    }

    public function seedRequest(string $url): Request
    {
        return $this->request($url, 1);
    }

    /**
     * With a total on page 1 every other page is asked for at once; without one each page asks for the next.
     */
    public function parse(Response $response): Generator
    {
        ['products' => $products, 'total' => $total] = $this->options->parser()::parseCategoryPage($response->getBody());
        if ($products === []) {
            $this->listing->reportEmpty($response);

            return;
        }

        yield from $this->listing->emit($products);

        $page = ListingPage::number($response);
        if ($page === 1 && $total > 0 && $this->options->urlTemplate !== '') {
            $this->everyPageRequested = true;
            yield from $this->remainingPages($total);

            return;
        }

        $next = $page + 1;
        if ($this->everyPageRequested || !$this->options->allowsPage($next)) {
            return;
        }
        $url = $this->nextPageUrl($response->getRequest()->getUri(), $next);
        if ($url !== null) {
            yield ParseResult::fromValue($this->request($url, $next));
        }
    }

    /**
     * @return Generator<mixed, ParseResult, mixed, mixed>
     */
    private function remainingPages(int $total): Generator
    {
        $lastPage = $this->options->lastPage($total, $this->pageSize());
        for ($page = 2; $page <= $lastPage; $page++) {
            $url = $this->options->templatedPageUrl($page);
            if ($url !== null) {
                yield ParseResult::fromValue($this->request($url, $page));
            }
        }
    }

    private function pageSize(): int
    {
        return max(1, $this->options->pageSize ?? self::DEFAULT_PAGE_SIZE);
    }

    private function nextPageUrl(string $current, int $page): ?string
    {
        $next = preg_replace(self::PAGE_PARAMETER, '${1}' . $page, $current);
        $next = preg_replace(self::OFFSET_SEGMENT, (string) (($page - 1) * $this->pageSize()), $next ?? $current);

        return $next === null || $next === $current ? $this->options->templatedPageUrl($page) : $next;
    }

    private function request(string $url, int $page): Request
    {
        return new Request('GET', $url, $this->parse(...), [
            ListingPage::NUMBER_OPTION => $page,
        ]);
    }
}
