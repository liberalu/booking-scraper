<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Parsers\ProductParser;
use App\Parsers\ScanUrlRewriter;
use App\Support\Config;
use App\Support\CrawlerUrlPolicy;
use App\Support\ParserRegistry;
use App\Support\UrlUtils;
use Closure;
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

final class ScanSpider extends BasicSpider
{
    public const string QUEUE_URL_OPTION = 'queue_url';

    /**
     * Statuses that mean "this page is gone", as opposed to a transient failure.
     */
    private const array GONE_STATUSES = [404, 410];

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

        $canonicalUrl = $request->getOptions()['canonical_url'] ?? null;
        $url = is_string($canonicalUrl) ? $canonicalUrl : $request->getUri();

        $queueUrl = self::queuedUrl($request);
        $status = $response->getStatus();
        if ($status >= 400) {
            $this->crawler->markRejected($queueUrl, $status);
            if (in_array($status, self::GONE_STATUSES, true)) {
                yield $this->decided($request, [
                    'kind' => 'unreachable',
                    'url' => $url,
                    'http_status' => $status,
                ]);
            } else {
                $this->crawler->increment('failed');
            }

            return;
        }

        $parser = $this->parser();
        $body = $response->getBody();
        $this->crawler->markFetched($queueUrl, $status, strlen($body));

        $parsed = $parser::parseProductPage($body);
        $gone = $this->hasReason($parsed, ProductParser::REASON_NO_SUCH_PRODUCT);
        $apiError = $this->hasReason($parsed, ProductParser::REASON_API_ERROR);

        if ($apiError || (!$gone && strlen($body) < 1024)) {
            $this->crawler->issues()->add('empty_response', 'response', $url, 'len=' . strlen($body));
        }
        if ($apiError) {
            // Like a 5xx: transient, so it must not count towards delisting.
            $this->crawler->increment('failed');

            return;
        }

        $rewritten = ($request->getOptions()['canonical_url'] ?? null) !== null;
        if (!$rewritten) {
            $requestUrl = explode('?', $request->getUri())[0];
            $responseUri = $response->getUri();
            $finalUrl = is_string($responseUri) ? $responseUri : '';
            if ($finalUrl !== '' && $finalUrl !== $requestUrl) {
                $contextBase = $this->context['base_url'] ?? null;
                $base = rtrim(is_string($contextBase) ? $contextBase : '', '/');
                $path = str_replace($base, '', $finalUrl);
                if ($path === '' || $path === '/' || substr_count($path, '/') === 1) {
                    $this->crawler->issues()->add(
                        'redirect_to_homepage',
                        'url',
                        $requestUrl,
                        "redirected to {$finalUrl}",
                    );
                }
            }
        }

        if ($gone) {
            // A 200 whose body says "no such product" — pegasas' GraphQL answers
            // an empty item list for a delisted SKU — is the API form of a 404.
            yield $this->decided($request, [
                'kind' => 'unreachable',
                'url' => $url,
                'http_status' => $status,
            ]);

            return;
        }

        if (($parsed['is_book_product'] ?? false) !== true) {
            yield $this->decided($request, [
                'kind' => 'non_product',
                'url' => $url,
                'book_score' => $parsed['book_score'] ?? 0,
                'book_score_reasons' => $parsed['book_score_reasons'] ?? [],
            ]);

            return;
        }

        $title = $parsed['title'] ?? null;
        if (!is_string($title) || trim($title) === '') {
            $this->crawler->issues()->add('missing_title', 'title', $url, 'product page parsed without a title');

            return;
        }

        if (($parsed['_emit_as'] ?? null) === 'book') {
            yield $this->decided($request, [
                'kind' => 'canonical',
                'url' => $url,
                'parsed' => $parsed,
            ]);

            return;
        }

        $item = [
            'kind' => 'book',
            'url' => $url,
            'parsed' => $parsed,
        ];
        $declared = $this->declaredCanonical($body, $url);
        if ($declared !== null) {
            $item['canonical_url'] = $declared;
        }

        yield $this->decided($request, $item);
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
        $urls = $this->strings($this->context['urls'] ?? null);
        $baseUrl = $this->baseUrl();
        foreach ($urls as $url) {
            CrawlerUrlPolicy::assertAllowed($url, $baseUrl);
        }

        $parser = $this->parser();

        return array_map(
            function (string $url) use ($parser): Request {

                $options = [
                    ...$this->requestOptions(),
                    self::QUEUE_URL_OPTION => $url,
                ];
                if (is_a($parser, ScanUrlRewriter::class, true)) {
                    $rewrite = $parser::rewriteScanUrl($url);
                    if ($rewrite !== null) {
                        CrawlerUrlPolicy::assertAllowed($rewrite['url'], $this->baseUrl());

                        return new Request('GET', $rewrite['url'], $this->parse(...), [
                            ...$options,
                            'headers' => $rewrite['headers'],
                            'canonical_url' => $url,
                        ]);
                    }
                }

                return new Request('GET', $url, $this->parse(...), $options);
            },
            $urls,
        );
    }

    /**
     * @return class-string<ProductParser>
     */
    private function parser(): string
    {
        $shop = $this->context['shop'] ?? null;

        return ParserRegistry::for(is_string($shop) ? $shop : 'vaga');
    }

    /**
     * @return array{allow_redirects: array{max: int, strict: bool, on_redirect: Closure}}
     */
    private function requestOptions(): array
    {
        $baseUrl = $this->baseUrl();

        return [
            'allow_redirects' => [
                'max' => 5,
                'strict' => true,
                'on_redirect' => static function (
                    RequestInterface $request,
                    ResponseInterface $response,
                    UriInterface $uri,
                ) use ($baseUrl): void {
                    CrawlerUrlPolicy::assertAllowed((string) $uri, $baseUrl);
                },
            ],
        ];
    }

    private function baseUrl(): string
    {
        $baseUrl = $this->context['base_url'] ?? null;
        if (is_string($baseUrl) && $baseUrl !== '') {
            return $baseUrl;
        }
        // bin/crawl starts scans with only `shop` and `urls`; the shop config
        // is the source of truth for its base URL anyway.
        $shop = $this->context['shop'] ?? null;
        if (!is_string($shop) || $shop === '') {
            throw new RuntimeException('Crawler base URL is missing');
        }

        return Config::forShop($shop)->baseUrl();
    }

    /**
     * @param array<string, mixed> $item
     */
    private function decided(Request $request, array $item): ParseResult
    {
        $queueUrl = self::queuedUrl($request);
        if ($queueUrl !== $item['url']) {
            $item['queue_url'] = $queueUrl;
        }

        return $this->item($item);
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
        $shop = $this->context['shop'] ?? null;
        if (!is_string($shop) || !Config::forShop($shop)->followCanonical()) {
            return null;
        }
        $pattern = '/<link\b(?=[^>]*\brel=["\']canonical["\'])[^>]*\bhref=["\']([^"\']+)["\']/i';
        if (preg_match($pattern, $body, $m) !== 1) {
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

    /**
     * @return list<string>
     */
    private function strings(mixed $values): array
    {
        if (!is_array($values)) {
            return [];
        }

        $strings = [];
        foreach ($values as $value) {
            if (is_string($value)) {
                $strings[] = $value;
            }
        }

        return $strings;
    }
}
