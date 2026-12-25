<?php

declare(strict_types=1);

namespace App\Crawler;

use Closure;

/**
 * Notices that the machine slept: the wall clock moved on, the monotonic one did not.
 */
final class SuspendDetector
{
    private const float TOLERANCE_S = 1.0;

    private ?float $lag = null;

    /**
     * @var Closure(): float seconds on a clock that stops while the machine sleeps
     */
    private readonly Closure $monotonic;

    /**
     * @param (Closure(): float)|null $monotonic
     */
    public function __construct(?Closure $monotonic = null)
    {
        $this->monotonic = $monotonic ?? static fn (): float => hrtime(true) / 1e9;
    }

    /**
     * Whether it slept since the previous call; the first call only sets the baseline.
     */
    public function hasSlept(): bool
    {
        $lag = microtime(true) - ($this->monotonic)();
        $slept = $this->lag !== null && $lag - $this->lag > self::TOLERANCE_S;
        $this->lag = $lag;

        return $slept;
    }
}
