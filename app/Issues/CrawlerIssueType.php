<?php

declare(strict_types=1);

namespace App\Issues;

/**
 * What a crawl can find wrong while it fetches and parses.
 *
 * A new case also needs a severity and a description in IssueMetadata.
 */
enum CrawlerIssueType: string
{
    case AttributeInvalidValue = 'attribute_invalid_value';
    case AttributeUnknownKey = 'attribute_unknown_key';
    case DiscoverBackend5xx = 'discover_backend_5xx';
    case DiscoverEmptyFirstPage = 'discover_empty_first_page';
    case DiscoverFetchFailed = 'discover_fetch_failed';
    case DiscoverZeroYield = 'discover_zero_yield';
    case DuplicateSitemapUrl = 'duplicate_sitemap_url';
    case EmptyResponse = 'empty_response';
    case FieldCleared = 'field_cleared';
    case FormatMismatch = 'format_mismatch';
    case HtmlInText = 'html_in_text';
    case InvalidIsbn = 'invalid_isbn';
    case InvalidPrice = 'invalid_price';
    case InvalidPriceOriginal = 'invalid_price_original';
    case InvalidUrl = 'invalid_url';
    case InvalidYear = 'invalid_year';
    case MissingPrice = 'missing_price';
    case MissingTitle = 'missing_title';
    case PriceHigherThanOriginal = 'price_higher_than_original';
    case SuspiciousTitle = 'suspicious_title';
    case UrlPatternFiltered = 'url_pattern_filtered';
    case YearPagesSwap = 'year_pages_swap';
    case ZeroPrice = 'zero_price';
}
