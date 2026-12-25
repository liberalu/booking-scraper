<?php

declare(strict_types=1);

namespace App\Discovery;

/**
 * The ways to find a shop's URLs; each is a [discover.<value>] block in the shop's TOML.
 */
enum DiscoveryStrategy: string
{
    case Sitemap = 'sitemap';
    case Categories = 'categories';
    case GraphQl = 'graphql';
    case LupaSearch = 'lupasearch';
    case IbibliotekaApi = 'ibiblioteka_api';
    case FullCrawl = 'full_crawl';
}
