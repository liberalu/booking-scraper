<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use App\Crawler\CrawlerContext;
use App\Crawler\CrawlItem;
use App\Discovery\UrlSource;
use App\Issues\CrawlerIssueType;
use Generator;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\Spider\ParseResult;

final readonly class SitemapDiscoverer implements Discoverer
{
    private const int CHILD_TIMEOUT_S = 30;
    private const string CHILD_USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) '
        . 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    public function __construct(
        private DiscoverOptions $options,
        private CrawlerContext $crawler,
    ) {
    }

    public function seedRequest(string $url): Request
    {
        return new Request('GET', $url, $this->parse(...), [
            ListingPage::NUMBER_OPTION => 1,
        ]);
    }

    public function parse(Response $response): Generator
    {
        $urls = $this->options->parser()::parseSitemapUrls($response->getBody(), $this->fetchChild(...));
        $unique = array_unique($urls);
        $duplicates = count($urls) - count($unique);
        if ($duplicates > 0) {
            $this->crawler->issues()->add(
                CrawlerIssueType::DuplicateSitemapUrl,
                'url',
                $response->getRequest()->getUri(),
                sprintf('%d duplicates in %d URLs', $duplicates, count($urls)),
            );
        }

        foreach ($unique as $url) {
            if (!$this->options->includesUrl($url)) {
                $this->crawler->incrementFiltered();

                continue;
            }
            yield ParseResult::item(CrawlItem::url($url, UrlSource::Sitemap));
        }
    }

    private function fetchChild(string $url): string
    {
        $body = @file_get_contents($url, false, stream_context_create([
            'http' => [
                'header' => 'User-Agent: ' . self::CHILD_USER_AGENT . "\r\n",
                'timeout' => self::CHILD_TIMEOUT_S,
            ],
        ]));
        if ($body === false) {
            $this->crawler->issues()->add(CrawlerIssueType::DiscoverFetchFailed, 'url', $url, 'child sitemap fetch failed');

            return '';
        }

        return $body;
    }
}
