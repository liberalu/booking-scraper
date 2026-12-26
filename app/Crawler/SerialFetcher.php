<?php

declare(strict_types=1);

namespace App\Crawler;

use App\DTO\FetchedPage;
use App\Support\Config;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Fetches one page at a time through FlareSolverr, whose browser session cannot be shared.
 */
final class SerialFetcher
{
    private const int MICROSECONDS = 1_000_000;

    private readonly FlareSolverr $flareSolverr;
    private readonly int $pause;
    private bool $isFirst = true;

    public function __construct(
        Config $config,
        private readonly CrawlerContext $crawler,
        ?FlareSolverr $flareSolverr = null,
    ) {
        $settings = $config->flaresolverr()
            ?? throw new RuntimeException("shop {$config->name} has no [flaresolverr] block");
        $this->flareSolverr = $flareSolverr ?? FlareSolverr::fromSettings($settings);
        $this->pause = (int) (max($config->downloadDelay(), $settings->minDelaySeconds) * self::MICROSECONDS);
    }

    /**
     * A failed fetch is activity too: with nothing running beside it, two timeouts would look like a stall.
     */
    public function get(string $url): FetchedPage
    {
        if (!$this->isFirst && $this->pause > 0) {
            Sleep::usleep($this->pause);
        }
        $this->isFirst = false;

        try {
            return $this->flareSolverr->get($url);
        } finally {
            $this->crawler->recordActivity();
        }
    }

    public function close(): void
    {
        $this->flareSolverr->close();
    }
}
