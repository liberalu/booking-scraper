<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Crawler\Discovery\DiscoverOptions;
use App\Crawler\Discovery\ListingPage;
use App\DTO\ParsedProduct;
use App\Enums\CrawlCounter;
use App\Enums\CrawlerIssueType;
use App\Support\Config;
use RoachPHP\ItemPipeline\Item;

/**
 * Category discovery for a shop Roach cannot fetch: through FlareSolverr, or from cards a browser already read.
 *
 * @phpstan-import-type Tally from CrawlerTypes
 */
final readonly class SerialCategoryDiscoverer
{
    private DiscoverOptions $options;
    private PersistItemProcessor $persistence;

    public function __construct(
        private Config $config,
        private CrawlerContext $crawler,
    ) {
        $this->options = DiscoverOptions::fromConfig($config);
        $this->persistence = new PersistItemProcessor($crawler);
    }

    /**
     * @param  non-empty-list<string>  $templates
     * @return Tally
     */
    public function run(array $templates, int $maxPages): array
    {
        $fetcher = new SerialFetcher($this->config, $this->crawler);

        try {
            foreach ($templates as $template) {
                $page = 1;
                while (($maxPages === 0 || $page <= $maxPages) && $this->discover($template, $page, $fetcher)) {
                    $page++;
                }
            }
        } finally {
            $fetcher->close();
        }

        return $this->crawler->tally();
    }

    /**
     * @param  list<ParsedProduct>  $products
     * @return Tally
     */
    public function persistBrowserListings(array $products): array
    {
        $this->persist(new ListingPage($this->options, $this->crawler, acceptsSoldOut: true), $products);

        return $this->crawler->tally();
    }

    /**
     * @return bool whether the next page is worth asking for
     */
    private function discover(string $template, int $number, SerialFetcher $fetcher): bool
    {
        $url = str_replace(DiscoverOptions::PAGE_PLACEHOLDER, (string) $number, $template);
        $page = $fetcher->get($url);
        if (!$page->isOk()) {
            $this->crawler->increment(CrawlCounter::Failed);
            $this->crawler->issues()->add(CrawlerIssueType::DiscoverFetchFailed, 'url', $url, "HTTP {$page->status}");

            return false;
        }

        $listing = new ListingPage($this->options, $this->crawler);
        $products = $this->options->parser()::parseCategoryPage($page->body)->products;
        if ($products === []) {
            $listing->reportEmptyPage($number, $url, $page->body);

            return false;
        }
        $this->persist($listing, $products);

        return true;
    }

    /**
     * @param list<ParsedProduct> $products
     */
    private function persist(ListingPage $listing, array $products): void
    {
        foreach ($listing->items($products) as $item) {
            $this->persistence->processItem(new Item($item));
        }
    }
}
