<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use App\Crawler\SpiderContext;
use App\Discovery\DiscoveryStrategy;
use App\Parsers\DiscoveryParser;
use App\Parsers\ProductParser;
use App\Support\Config;
use App\Support\ParserRegistry;
use RuntimeException;

/**
 * What bin/crawl asked one discover run to do.
 */
final readonly class DiscoverOptions
{
    public const string PAGE_PLACEHOLDER = '{page}';
    private const string DEFAULT_SHOP = 'vaga';

    /**
     * @param list<string> $seedUrls
     * @param array<string, true> $stableUrls normalised URLs classified recently enough to skip
     * @param list<string> $categoryIds
     */
    private function __construct(
        public string $shop,
        public DiscoveryStrategy $strategy,
        public ?int $runId,
        public string $baseUrl,
        public array $seedUrls,
        public string $urlTemplate,
        public ?int $pageSize,
        public int $maxPages,
        public array $stableUrls,
        public array $categoryIds,
        public int $subdivideFactor,
        public int $subdivideMinPageSize,
        private string $urlIncludePattern,
    ) {
    }

    public static function fromContext(SpiderContext $context): self
    {
        $seeds = $context->strings('seed_urls');
        $startUrl = $context->string('start_url');

        return new self(
            shop: $context->string('shop', self::DEFAULT_SHOP),
            strategy: DiscoveryStrategy::tryFrom($context->string('strategy')) ?? DiscoveryStrategy::Sitemap,
            runId: $context->int('run_id'),
            baseUrl: $context->string('base_url'),
            seedUrls: $seeds === [] && $startUrl !== '' ? [$startUrl] : $seeds,
            urlTemplate: $context->string('url_template'),
            pageSize: $context->int('page_size'),
            maxPages: $context->int('max_pages') ?? 0,
            stableUrls: $context->set('stable_urls'),
            categoryIds: $context->strings('category_ids'),
            subdivideFactor: max(2, $context->int('subdivide_factor') ?? 5),
            subdivideMinPageSize: max(1, $context->int('subdivide_min_page_size') ?? 1),
            urlIncludePattern: $context->string('url_include_pattern'),
        );
    }

    /**
     * For a listing that no spider walks: only what tells the shop's own product URLs apart.
     */
    public static function fromConfig(Config $config): self
    {
        return self::fromContext(new SpiderContext([
            'shop' => $config->name,
            'strategy' => DiscoveryStrategy::Categories->value,
            'base_url' => $config->baseUrl(),
            'url_include_pattern' => $config->urlIncludePattern(),
        ]));
    }

    /**
     * @return class-string<ProductParser&DiscoveryParser>
     */
    public function parser(): string
    {
        $parser = ParserRegistry::for($this->shop);
        if (!is_a($parser, DiscoveryParser::class, true)) {
            throw new RuntimeException("Parser {$parser} does not support discovery.");
        }

        return $parser;
    }

    public function includesUrl(string $url): bool
    {
        // Not '#' as the delimiter: shop patterns exclude fragments with [^/?#].
        return $this->urlIncludePattern === '' || preg_match('~' . $this->urlIncludePattern . '~', $url) === 1;
    }

    public function allowsPage(int $page): bool
    {
        return $this->maxPages <= 0 || $page <= $this->maxPages;
    }

    public function lastPage(int $total, int $pageSize): int
    {
        $last = (int) ceil($total / $pageSize);

        return $this->maxPages > 0 ? min($last, $this->maxPages) : $last;
    }

    /**
     * @return ?string null when the shop has no single listing URL to fill in
     */
    public function templatedPageUrl(int $page): ?string
    {
        return $this->urlTemplate === ''
            ? null
            : str_replace(self::PAGE_PLACEHOLDER, (string) $page, $this->urlTemplate);
    }
}
