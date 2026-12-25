<?php

declare(strict_types=1);

namespace App\Issues;

/**
 * Values of validation_issues.lifecycle_state and scrape_failures.lifecycle_state.
 */
enum LifecycleState: string
{
    case New = 'new';
    case Acknowledged = 'acknowledged';
    case Snoozed = 'snoozed';
    case Resolved = 'resolved';

    public const array ALL = [self::New->value, self::Acknowledged->value, self::Snoozed->value, self::Resolved->value];

    /**
     * The filter value for issues nobody has dealt with; not a stored state.
     */
    public const string FILTER_OPEN = 'open';
}
