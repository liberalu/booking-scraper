<?php

declare(strict_types=1);

namespace App\Enums;

enum RunPhase: string
{
    case Scan = 'scan';
    case Discover = 'discover';
    case Match = 'match';
    case Validate = 'validate';

    /**
     * scrape_runs.phase of a discover run is this and its strategy.
     */
    public const string DISCOVER_PREFIX = 'discover_';

    /**
     * Phases that fetch nothing from the shop.
     */
    public const array OFFLINE = [self::Match->value, self::Validate->value];

    /**
     * @return array{string, string} a scrape_runs.phase as the phase and its strategy
     */
    public static function split(string $phase): array
    {
        return str_starts_with($phase, self::DISCOVER_PREFIX)
            ? [self::Discover->value, substr($phase, strlen(self::DISCOVER_PREFIX))]
            : [$phase, ''];
    }
}
