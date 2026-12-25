<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Issues\CrawlerIssueType;
use App\Models\DiscoveredUrl;
use App\Parsers\PricedByListing;
use App\Parsers\ProductParser;
use App\Parsers\ScanUrlRewriter;
use App\Support\Config;
use App\Support\CrawlerUrlPolicy;
use App\Support\ParserRegistry;
use App\Support\UrlUtils;
use Generator;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use RoachPHP\Downloader\Middleware\RequestDeduplicationMiddleware;
use RoachPHP\Extensions\LoggerExtension;
use RoachPHP\Extensions\StatsCollectorExtension;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\Spider\BasicSpider;
use RoachPHP\Spider\ParseResult;
use RuntimeException;

/**
 * @phpstan-import-type Payload from CrawlItem
 */
final class ScanSpider extends BasicSpider
{
    public const string QUEUE_URL_OPTION = 'queue_url';
    private const string BOOK_URL_OPTION = 'canonical_url';
    private const string DEFAULT_SHOP = 'vaga';
    private const int MAX_REDIRECTS = 5;

    /**
     * Bytes. A real product page is never this short; an error or an empty shell is.
     */
    private const int SHORTEST_PAGE = 1024;

    private const string CANONICAL_LINK = '/<link\b(?=[^>]*\brel=["\']canonical["\'])[^>]*\bhref=["\']([^"\']+)["\']/i';

    public array $itemProcessors = [PersistItemProcessor::class];

    /**
     * Roach's default HttpErrorMiddleware drops every non-2xx response before
     * parse(), so a product page that vanished was never recorded and its book
     * stayed active for good. parse() sees every status instead.
     */
    public array $downloaderMiddleware = [RequestDeduplicationMiddleware::class];

    public array $extensions = [
        LoggerExtension::class,
        StatsCollectorExtension::class,
        ActivityExtension::class,
    ];

    public function __construct(
        private readonly CrawlerContext $crawler = new CrawlerContext(),
    ) {
        parent::__construct();
    }

    /**
     * @return Generator<mixed, ParseResult, mixed, mixed>
     */
    public function parse(Response $response): Generator
    {
        $request = $response->getRequest();
        $url = $this->bookUrl($request);
        $status = $response->getStatus();

        $item = $status >= 400
            ? $this->reject($request, $url, $status)
            : $this->judge($request, $url, $status, $response->getBody());
        if ($item === null) {
            return;
        }

        $queueUrl = self::queuedUrl($request);
        if ($queueUrl !== $item['url']) {
            $item['queue_url'] = $queueUrl;
        }

        yield $this->item($item);
    }

    /**
     * The request may encode or rewrite the URL; the queue row keeps the original.
     */
    public static function queuedUrl(Request $request): string
    {
        $url = $request->getOptions()[self::QUEUE_URL_OPTION] ?? null;

        return is_string($url) ? $url : $request->getUri();
    }

    protected function initialRequests(): array
    {
        $baseUrl = $this->baseUrl();
        $urls = $this->options()->strings('urls');
        foreach ($urls as $url) {
            CrawlerUrlPolicy::assertAllowed($url, $baseUrl);
        }

        return array_map(fn (string $url): Request => $this->pageRequest($url, $baseUrl), $urls);
    }

    private function pageRequest(string $url, string $baseUrl): Request
    {
        $options = [
            'allow_redirects' => [
                'max' => self::MAX_REDIRECTS,
                'strict' => true,
                'on_redirect' => static function (
                    RequestInterface $request,
                    ResponseInterface $response,
                    UriInterface $uri,
                ) use ($baseUrl): void {
                    CrawlerUrlPolicy::assertAllowed((string) $uri, $baseUrl);
                },
            ],
            self::QUEUE_URL_OPTION => $url,
        ];

        $parser = $this->parser();
        $rewrite = is_a($parser, ScanUrlRewriter::class, true) ? $parser::rewriteScanUrl($url) : null;
        if ($rewrite === null) {
            return new Request('GET', $url, $this->parse(...), $options);
        }

        CrawlerUrlPolicy::assertAllowed($rewrite['url'], $baseUrl);

        return new Request('GET', $rewrite['url'], $this->parse(...), [
            ...$options,
            'headers' => $rewrite['headers'],
            self::BOOK_URL_OPTION => $url,
        ]);
    }

    /**
     * The page's own URL, also when it was fetched through the shop's API.
     */
    private function bookUrl(Request $request): string
    {
        $url = $request->getOptions()[self::BOOK_URL_OPTION] ?? null;

        return is_string($url) ? $url : $request->getUri();
    }

    /**
     * @return Payload|null null for a transient failure, which decides nothing about the URL
     */
    private function reject(Request $request, string $url, int $status): ?array
    {
        $this->crawler->markRejected(self::queuedUrl($request), $status);
        if (in_array($status, DiscoveredUrl::GONE_STATUSES, true)) {
            return CrawlItem::unreachable($url, $status);
        }
        $this->crawler->increment(CrawlCounter::Failed);

        return null;
    }

    /**
     * @return Payload|null null when the page decides nothing about the URL
     */
    private function judge(Request $request, string $url, int $status, string $body): ?array
    {
        $this->crawler->markFetched(self::queuedUrl($request), $status, strlen($body));

        $parsed = $this->parser()::parseProductPage($body);
        $gone = $this->hasReason($parsed, ProductParser::REASON_NO_SUCH_PRODUCT);
        $apiError = $this->hasReason($parsed, ProductParser::REASON_API_ERROR);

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
        if (($parsed['is_book_product'] ?? false) !== true) {
            return CrawlItem::nonProduct($url, $parsed);
        }

        $title = $parsed['title'] ?? null;
        if (!is_string($title) || trim($title) === '') {
            $this->crawler->issues()->add(CrawlerIssueType::MissingTitle, 'title', $url, 'product page parsed without a title');

            return null;
        }
        if (($parsed['_emit_as'] ?? null) === 'book') {
            return CrawlItem::canonical($url, $parsed);
        }

        if (is_a($this->parser(), PricedByListing::class, true)) {
            unset($parsed['price'], $parsed['price_original']);
            $parsed[PricedByListing::PRICE_LEFT_OUT] = true;
        }

        $item = CrawlItem::book($url, $parsed);
        $declared = $this->declaredCanonical($body, $url);
        if ($declared !== null) {
            $item['canonical_url'] = $declared;
        }

        return $item;
    }

    private function options(): SpiderContext
    {
        return new SpiderContext($this->context);
    }

    /**
     * @return class-string<ProductParser>
     */
    private function parser(): string
    {
        return ParserRegistry::for($this->options()->string('shop', self::DEFAULT_SHOP));
    }

    private function baseUrl(): string
    {
        $baseUrl = $this->options()->string('base_url');
        if ($baseUrl !== '') {
            return $baseUrl;
        }
        // The shop config is the source of truth for a scan started without one.
        $shop = $this->options()->string('shop');
        if ($shop === '') {
            throw new RuntimeException('Crawler base URL is missing');
        }

        return Config::forShop($shop)->baseUrl();
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private function hasReason(array $parsed, string $key): bool
    {
        $reasons = $parsed['book_score_reasons'] ?? null;
        if (!is_array($reasons)) {
            return false;
        }

        return array_any($reasons, static fn (mixed $reason): bool => is_array($reason) && ($reason['key'] ?? null) === $key);
    }

    /**
     * The page's <link rel="canonical"> when the shop opts in and it names a
     * different product URL on the same host; null otherwise.
     */
    private function declaredCanonical(string $body, string $url): ?string
    {
        $shop = $this->options()->string('shop');
        if ($shop === '' || !Config::forShop($shop)->followCanonical()) {
            return null;
        }
        if (preg_match(self::CANONICAL_LINK, $body, $m) !== 1) {
            return null;
        }
        $canonical = UrlUtils::normalize(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $base = rtrim($this->baseUrl(), '/');
        if ($canonical === UrlUtils::normalize($url)
            || $canonical === $base
            || parse_url($canonical, PHP_URL_HOST) !== parse_url($base, PHP_URL_HOST)) {
            return null;
        }

        return $canonical;
    }
}
