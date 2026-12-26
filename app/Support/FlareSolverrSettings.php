<?php

declare(strict_types=1);

namespace App\Support;

use App\Crawler\FlareSolverr;

/**
 * The [flaresolverr] block of a shop's config.
 */
final readonly class FlareSolverrSettings
{
    /**
     * @param float $minDelaySeconds the shortest pause between requests, whatever download_delay says
     * @param bool $stopsOnRateLimit end the scan on the first 429 and leave the rest of the queue for a resume
     */
    public function __construct(
        public string $endpoint,
        public int $maxTimeoutMs,
        public int $sessionTtlMinutes,
        public float $minDelaySeconds,
        public bool $stopsOnRateLimit,
    ) {
    }

    public function client(): FlareSolverr
    {
        return new FlareSolverr($this->endpoint, $this->maxTimeoutMs, $this->sessionTtlMinutes);
    }
}
