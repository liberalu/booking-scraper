<?php

declare(strict_types=1);

namespace App\Parsers;

use App\DTO\ParsedListing;

interface DiscoveryParser
{
    /**
     * @param  (callable(string): string)|null  $fetchChild
     * @return list<string>
     */
    public static function parseSitemapUrls(string $content, ?callable $fetchChild = null): array;

    public static function parseCategoryPage(string $content): ParsedListing;
}
