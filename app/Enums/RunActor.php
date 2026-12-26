<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Values of scrape_run_events.actor.
 */
enum RunActor: string
{
    case Operator = 'operator';
    case System = 'system';
}
