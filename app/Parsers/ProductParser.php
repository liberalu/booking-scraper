<?php

declare(strict_types=1);

namespace App\Parsers;

use App\Crawler\CrawlerTypes;

/**
 * @phpstan-import-type ParsedItem from CrawlerTypes
 */
interface ProductParser
{
    /**
     * book_score_reasons key: the shop's API answered that the product does not exist.
     */
    public const string REASON_NO_SUCH_PRODUCT = 'graphql_no_match';

    /**
     * book_score_reasons key: the shop's API failed, which says nothing about the product.
     */
    public const string REASON_API_ERROR = 'graphql_error';

    /**
     * @return ParsedItem
     */
    public static function parseProductPage(string $content): array;
}
