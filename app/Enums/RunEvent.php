<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Values of scrape_run_events.event_type.
 */
enum RunEvent: string
{
    case Started = 'started';
    case Paused = 'paused';
    case Resumed = 'resumed';
    case StopRequested = 'stop_requested';
    case RetryFailures = 'retry_failures';
    case RequestRetried = 'request_retried';
    case Rerun = 'rerun';
    case Continued = 'continued';
    case ResumedAfterFailure = 'resumed_after_failure';
    case Completed = 'completed';
    case Failed = 'failed';
    case Subdivided = 'subdivided';
    case Restarted = 'restarted';
    case ChainSkipped = 'chain_skipped';
}
