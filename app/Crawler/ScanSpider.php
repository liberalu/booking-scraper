<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Enums\CrawlCounter;
use App\Enums\UrlSource;
use App\Models\DiscoveredUrl;
use App\Parsers\ParserRegistry;
use App\Parsers\ProductParser;
use App\Parsers\ScanUrlRewriter;
use App\Support\Config;
use App\Support\CrawlerUrlPolicy;
use Generator;
use Override;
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

    #[Override]
    public array $itemProcessors = [PersistItemProcessor::class];

    /**
     * Roach's default HttpErrorMiddleware drops every non-2xx response before
     * parse(), so a product page that vanished was never recorded and its book
     * stayed active for good. parse() sees every status instead.
     */
    #[Override]
    public array $downloaderMiddleware = [RequestDeduplicationMiddleware::class];

    #[Override]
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
            : new ProductPage($this->shop(), $this->baseUrl(), $this->crawler)
                ->judge($url, self::queuedUrl($request), $status, $response->getBody());
        if ($item === null) {
            return;
        }

        $queueUrl = self::queuedUrl($request);
        if ($queueUrl !== $item['url']) {
            $item['queue_url'] = $queueUrl;
        }

        yield $this->item($item);

        // For the next scan: this run's queue is already written.
        foreach (CrawlItem::volumeUrls($item) as $volumeUrl) {
            yield $this->item(CrawlItem::url($volumeUrl, UrlSource::Category));
        }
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

    private function options(): SpiderContext
    {
        return new SpiderContext($this->context);
    }

    /**
     * @return class-string<ProductParser>
     */
    private function parser(): string
    {
        return ParserRegistry::for($this->shop());
    }

    private function shop(): string
    {
        return $this->options()->string('shop', self::DEFAULT_SHOP);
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
}
