<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Which of a shop's known URLs a scan visits.
 */
enum ScanMode: string
{
    /**
     * URLs that are not products yet, and active books nobody has seen for a while.
     */
    case Delta = 'delta';
    case Full = 'full';
    /**
     * The first few of a delta scan, to try a shop out.
     */
    case Sample = 'sample';
}
