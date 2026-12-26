<?php

declare(strict_types=1);

namespace App\Crawler;

use App\DTO\FetchedPage;
use App\Enums\CrawlCounter;
use App\Support\Config;
use RoachPHP\ItemPipeline\Item;
use Throwable;

/**
 * ScanSpider for a shop behind FlareSolverr: the same verdicts, one page at a time.
 *
 * @phpstan-import-type Tally from CrawlerTypes
 */
final readonly class SerialScanner
{
    private const int TOO_MANY_REQUESTS = 429;

    /**
     * Cloudflare's rate limiter answers this with a 200.
     */
    private const string RATE_LIMITED_BODY = 'local_rate_limited';

    private ProductPage $page;
    private PersistItemProcessor $persistence;

    public function __construct(
        private Config $config,
        private CrawlerContext $crawler,
        private ?FlareSolverr $flareSolverr = null,
    ) {
        $this->page = new ProductPage($config->name, $config->baseUrl(), $crawler);
        $this->persistence = new PersistItemProcessor($crawler);
    }

    /**
     * @param  iterable<string>  $urls
     * @return Tally
     */
    public function run(iterable $urls): array
    {
        $fetcher = new SerialFetcher($this->config, $this->crawler, $this->flareSolverr);

        try {
            foreach ($urls as $url) {
                $this->crawler->tick();
                $this->scan($url, $fetcher);
            }
        } finally {
            $fetcher->close();
        }

        return $this->crawler->tally();
    }

    private function scan(string $url, SerialFetcher $fetcher): void
    {
        $this->crawler->markSending($url);

        try {
            $page = $fetcher->get($url);
        } catch (Throwable $throwable) {
            $this->reject($url, null, $throwable->getMessage());

            return;
        }

        if ($this->mustStop($page)) {
            $this->crawler->markFetchFailed($url, self::TOO_MANY_REQUESTS);

            throw new RateLimited("HTTP 429 from {$this->config->name}; scan stopped with the remaining queue intact");
        }
        if (!$page->isOk()) {
            $this->reject($url, $page->status);

            return;
        }

        $item = $this->page->judge($url, $url, $page->status, $page->body);
        if ($item !== null) {
            $this->persistence->processItem(new Item($item));
        }
    }

    private function reject(string $url, ?int $httpStatus, ?string $detail = null): void
    {
        $this->crawler->increment(CrawlCounter::Failed);
        fwrite(STDERR, sprintf("  fetch failed  %s  %s\n", $url, $detail ?? "HTTP {$httpStatus}"));
        $this->crawler->markFetchFailed($url, $httpStatus, $detail);
    }

    private function mustStop(FetchedPage $page): bool
    {
        return $this->config->flaresolverr()?->stopsOnRateLimit === true
            && ($page->status === self::TOO_MANY_REQUESTS || trim($page->body) === self::RATE_LIMITED_BODY);
    }
}
