<?php

declare(strict_types=1);

namespace App\Crawler;

/**
 * What a crawl counts as it goes.
 */
enum CrawlCounter: string
{
    case Added = 'added';
    case Updated = 'updated';
    case Urls = 'urls';
    case NonProduct = 'non_product';
    case Canonical = 'canonical';
    case Failed = 'failed';
}
