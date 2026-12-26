<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Enums\CrawlCounter;
use App\Enums\CrawlerIssueType;
use App\Parsers\ParserRegistry;
use App\Parsers\PricedByListing;
use App\Parsers\ProductParser;
use App\Support\Config;
use App\Support\UrlUtils;

/**
 * Decides what a fetched product page says about its URL, however it was fetched.
 *
 * @phpstan-import-type Payload from CrawlItem
 */
final readonly class ProductPage
{
    /**
     * Bytes. A real product page is never this short; an error or an empty shell is.
     */
    private const int SHORTEST_PAGE = 1024;

    private const string CANONICAL_LINK = '/<link\b(?=[^>]*\brel=["\']canonical["\'])[^>]*\bhref=["\']([^"\']+)["\']/i';

    /**
     * @var class-string<ProductParser>
     */
    private string $parser;

    public function __construct(
        private string $shop,
        private string $baseUrl,
        private CrawlerContext $crawler,
    ) {
        $this->parser = ParserRegistry::for($shop);
    }

    /**
     * @return Payload|null null when the page decides nothing about the URL
     */
    public function judge(string $url, string $queuedUrl, int $status, string $body): ?array
    {
        $this->crawler->markFetched($queuedUrl, $status, strlen($body));

        $parsed = ($this->parser)::parseProductPage($body);
        $gone = $parsed->hasReason(ProductParser::REASON_NO_SUCH_PRODUCT);
        $apiError = $parsed->hasReason(ProductParser::REASON_API_ERROR);

        if ($apiError || (!$gone && strlen($body) < self::SHORTEST_PAGE)) {
            $this->crawler->issues()->add(CrawlerIssueType::EmptyResponse, 'response', $url, 'len=' . strlen($body));
        }
        if ($apiError) {
            // Like a 5xx: transient, so it must not count towards delisting.
            $this->crawler->increment(CrawlCounter::Failed);

            return null;
        }
        if ($gone) {
            // A 200 whose body says "no such product" — pegasas' GraphQL answers
            // an empty item list for a delisted SKU — is the API form of a 404.
            return CrawlItem::unreachable($url, $status);
        }
        if (!$parsed->isBook()) {
            return CrawlItem::nonProduct($url, $parsed);
        }

        if ($parsed->title() === null) {
            $this->crawler->issues()->add(CrawlerIssueType::MissingTitle, 'title', $url, 'product page parsed without a title');

            return null;
        }
        if ($parsed->isCanonicalBook()) {
            return CrawlItem::canonical($url, $parsed);
        }

        if (is_a($this->parser, PricedByListing::class, true)) {
            $parsed = $parsed->withoutPrice();
        }

        $item = CrawlItem::book($url, $parsed);
        $declared = $this->declaredCanonical($body, $url);
        if ($declared !== null) {
            $item['canonical_url'] = $declared;
        }

        return $item;
    }

    /**
     * The page's <link rel="canonical"> when the shop opts in and it names a
     * different product URL on the same host; null otherwise.
     */
    private function declaredCanonical(string $body, string $url): ?string
    {
        if (!Config::forShop($this->shop)->followCanonical()) {
            return null;
        }
        if (preg_match(self::CANONICAL_LINK, $body, $m) !== 1) {
            return null;
        }
        $canonical = UrlUtils::normalize(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $base = rtrim($this->baseUrl, '/');
        if ($canonical === UrlUtils::normalize($url)
            || $canonical === $base
            || parse_url($canonical, PHP_URL_HOST) !== parse_url($base, PHP_URL_HOST)) {
            return null;
        }

        return $canonical;
    }
}
