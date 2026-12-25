<?php

declare(strict_types=1);

namespace App\Discovery;

/**
 * Values of discovered_urls.source: where a URL was first found.
 */
enum UrlSource: string
{
    case Sitemap = 'sitemap';
    case Category = 'category';
    case FullCrawl = 'full_crawl';
}
