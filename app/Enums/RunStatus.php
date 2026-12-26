<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Values of scrape_runs.status.
 */
enum RunStatus: string
{
    case Running = 'running';
    case Paused = 'paused';
    case Stopping = 'stopping';
    case Completed = 'completed';
    case Failed = 'failed';

    /**
     * The crawl has not ended yet.
     */
    public const array ACTIVE = [self::Running->value, self::Stopping->value, self::Paused->value];

    /**
     * The crawl has not ended and nobody asked it to stop.
     */
    public const array WORKING = [self::Running->value, self::Paused->value];

    public const array FINISHED = [self::Completed->value, self::Failed->value];
    public const array ALL = [...self::ACTIVE, ...self::FINISHED];
}
