<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Crawler\Discovery\CategoryDiscoverer;
use App\Crawler\Discovery\Discoverer;
use App\Crawler\Discovery\DiscoverOptions;
use App\Crawler\Discovery\FullCrawlDiscoverer;
use App\Crawler\Discovery\GraphQlDiscoverer;
use App\Crawler\Discovery\IbibliotekaDiscoverer;
use App\Crawler\Discovery\LupaSearchDiscoverer;
use App\Crawler\Discovery\SitemapDiscoverer;
use App\Discovery\DiscoveryStrategy;
use Generator;
use Override;
use RoachPHP\Extensions\LoggerExtension;
use RoachPHP\Extensions\StatsCollectorExtension;
use RoachPHP\Http\Response;
use RoachPHP\Spider\BasicSpider;
use RoachPHP\Spider\ParseResult;

/**
 * Finds a shop's URLs. How is up to the strategy; see App\Crawler\Discovery.
 */
final class DiscoverSpider extends BasicSpider
{
    #[Override]
    public array $itemProcessors = [PersistItemProcessor::class];

    #[Override]
    public array $extensions = [
        LoggerExtension::class,
        StatsCollectorExtension::class,
        ActivityExtension::class,
    ];

    private ?DiscoverOptions $options = null;
    private ?Discoverer $discoverer = null;

    public function __construct(
        private readonly CrawlerContext $crawler = new CrawlerContext(),
    ) {
        parent::__construct();
    }

    /**
     * @return Generator<mixed, ParseResult, mixed, mixed>
     */
    public function parse(Response $response): Generator
    {
        yield from $this->discoverer()->parse($response);
    }

    protected function initialRequests(): array
    {
        return array_map($this->discoverer()->seedRequest(...), $this->options()->seedUrls);
    }

    private function options(): DiscoverOptions
    {
        return $this->options ??= DiscoverOptions::fromContext(new SpiderContext($this->context));
    }

    /**
     * Built once: Roach sets the context after the constructor, and a strategy remembers earlier pages.
     */
    private function discoverer(): Discoverer
    {
        return $this->discoverer ??= match ($this->options()->strategy) {
            DiscoveryStrategy::Categories => new CategoryDiscoverer($this->options(), $this->crawler),
            DiscoveryStrategy::GraphQl => new GraphQlDiscoverer($this->options(), $this->crawler),
            DiscoveryStrategy::LupaSearch => new LupaSearchDiscoverer($this->options(), $this->crawler),
            DiscoveryStrategy::IbibliotekaApi => new IbibliotekaDiscoverer($this->options(), $this->crawler),
            DiscoveryStrategy::FullCrawl => new FullCrawlDiscoverer($this->options(), $this->crawler),
            DiscoveryStrategy::Sitemap => new SitemapDiscoverer($this->options(), $this->crawler),
        };
    }
}
