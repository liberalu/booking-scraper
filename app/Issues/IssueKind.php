<?php

declare(strict_types=1);

namespace App\Issues;

/**
 * Which table a listed issue comes from.
 */
enum IssueKind: string
{
    case Validation = 'validation';
    case ScrapeFailure = 'scrape_failure';
}
