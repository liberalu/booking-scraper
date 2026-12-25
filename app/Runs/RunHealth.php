<?php

declare(strict_types=1);

namespace App\Runs;

enum RunHealth: string
{
    case Healthy = 'healthy';

    /**
     * The process is alive but a request has been in flight for too long.
     */
    case Stuck = 'stuck';

    /**
     * The heartbeat stopped.
     */
    case Dead = 'dead';
}
