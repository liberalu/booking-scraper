<?php

declare(strict_types=1);

namespace App\Crawler;

use RuntimeException;

/**
 * The shop asked to stop; the run is resumable and its queue is intact.
 */
final class RateLimited extends RuntimeException
{
}
