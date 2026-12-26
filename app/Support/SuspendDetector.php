<?php

declare(strict_types=1);

namespace App\Support;

use Closure;

/**
 * Notices that the machine slept: the wall clock moved on, the monotonic one did not.
 */
final class SuspendDetector
{
    private ?float $lag = null;

    /**
     * @var Closure(): int nanoseconds on a clock that stops while the machine sleeps
     */
    private readonly Closure $monotonic;

    /**
     * @param (Closure(): int)|null $monotonic
     */
    public function __construct(?Closure $monotonic = null)
    {
        $this->monotonic = $monotonic ?? static fn (): int => hrtime(true);
    }

    /**
     * Whether it slept a second or more since the previous call; the first call only sets the baseline.
     */
    public function hasSlept(): bool
    {
        $lag = microtime(true) - ($this->monotonic)() / 1e9;
        $slept = $this->lag !== null && (int) ($lag - $this->lag) > 0;
        $this->lag = $lag;

        return $slept;
    }
}
