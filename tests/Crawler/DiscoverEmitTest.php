<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\DiscoverSpider;
use App\Discovery\IbibliotekaApiUrls;
use App\Support\Config;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\ItemPipeline\ItemInterface;
use RoachPHP\Spider\ParseResult;
use Tests\Support\Typed;

final class DiscoverEmitTest extends TestCase
{
    public function testAFullListingRowEmitsAUrlAndABook(): void
    {
        $items = $this->emit($this->spider(), [[
            'url' => 'https://vaga.lt/a-book',
            'title' => 'A Book',
            'author' => 'An Author',
            'price' => '12.34',
        ]]);

        self::assertCount(2, $items);
        self::assertSame('url', $items[0]['kind']);
        self::assertSame('category', $items[0]['source']);
        self::assertSame('book', $items[1]['kind']);
        self::assertSame('A Book', Typed::array($items[1]['parsed'])['title']);
        self::assertSame('12.34', Typed::array($items[1]['parsed'])['price']);
    }

    public function testRelativeUrlsAreAbsolutisedAgainstBaseUrl(): void
    {
        $items = $this->emit($this->spider(), [[
            'url' => '/relative-book',
            'title' => 'T',
            'price' => '1.00',
        ]]);

        self::assertSame('https://vaga.lt/relative-book', $items[0]['url']);
    }

    /**
     * Its pattern holds a '#', which once ended the regex early and dropped every URL.
     */
    public function testAShopPatternMayExcludeUrlFragments(): void
    {
        $spider = $this->spider([
            'url_include_pattern' => Config::forShop('baltoslankos')->urlIncludePattern() ?? '',
        ]);

        $items = $this->emit($spider, [
            [
                'url' => 'https://baltoslankos.lt/p/vakar-3630',
            ],
            [
                'url' => 'https://baltoslankos.lt/c/knygos-2',
            ],
        ]);

        self::assertSame(['https://baltoslankos.lt/p/vakar-3630'], array_column($items, 'url'));
    }

    /**
     * @param array<mixed> $product
     */
    #[DataProvider('incompleteListings')]
    public function testIncompleteRowsStillRecordTheUrlButNoBook(array $product): void
    {

        $items = $this->emit($this->spider(), [$product]);

        self::assertCount(1, $items);
        self::assertSame('url', $items[0]['kind']);
    }

    public static function incompleteListings(): Iterator
    {
        yield 'no price' => [[
            'url' => 'https://vaga.lt/x',
            'title' => 'T',
            'price' => null,
        ]];
        yield 'no title' => [[
            'url' => 'https://vaga.lt/x',
            'title' => null,
            'price' => '1.00',
        ]];
        yield 'price missing entirely' => [[
            'url' => 'https://vaga.lt/x',
            'title' => 'T',
        ]];
    }

    public function testKnownNonBookRecordsTheUrlButNeverABookRow(): void
    {

        $items = $this->emit($this->spider(), [[
            'url' => 'https://vaga.lt/board-game',
            'title' => 'Stalo žaidimas',
            'price' => '25.00',
            'is_book_product' => false,
        ]]);

        self::assertCount(1, $items);
        self::assertSame('url', $items[0]['kind']);
    }

    public function testACardThatLooksLikeAToyRecordsItsUrlButNoBook(): void
    {
        $items = $this->emit($this->spider(), [[
            'url' => 'https://vaga.lt/stalo-zaidimas-monopolis',
            'title' => 'Stalo žaidimas Monopolis',
            'price' => '29.99',
        ]]);

        self::assertCount(1, $items);
        self::assertSame('url', $items[0]['kind']);
    }

    public function testACardTypedNonBookByItsParserRecordsItsUrlButNoBook(): void
    {
        $items = $this->emit($this->spider(), [[
            'url' => 'https://vaga.lt/sasiuvinis',
            'title' => 'Sąsiuvinis A5',
            'price' => '2.50',
            'type' => 'non_book',
        ]]);

        self::assertCount(1, $items);
        self::assertSame('url', $items[0]['kind']);
    }

    public function testASparseBookCardIsStillABook(): void
    {
        $items = $this->emit($this->spider(), [[
            'url' => 'https://vaga.lt/romanas',
            'title' => 'Romanas',
            'price' => '12.00',
        ]]);

        self::assertCount(2, $items, 'a listing card without ISBN or author must not be turned away');
        self::assertSame('book', $items[1]['kind']);
    }

    public function testRowsWithoutAUrlAreSkippedEntirely(): void
    {
        self::assertSame([], $this->emit($this->spider(), [
            [
                'title' => 'No URL',
                'price' => '1.00',
            ],
            [
                'url' => '',
                'title' => 'Empty URL',
                'price' => '1.00',
            ],
        ]));
    }

    public function testListingDefaultsInStockTrue(): void
    {
        $items = $this->emit($this->spider(), [[
            'url' => 'https://vaga.lt/x',
            'title' => 'T',
            'price' => '1.00',
        ]]);

        self::assertTrue(Typed::array($items[1]['parsed'])['in_stock']);
    }

    public function testPageOneEnqueuesEveryRemainingPageUpfront(): void
    {

        $pages = $this->enqueuedPages(total: 350, maxPages: 0);

        self::assertSame([2, 3, 4], $pages, 'ceil(350/100) = 4 pages');
    }

    public function testMaxPagesCapsTheUpfrontEnqueue(): void
    {
        self::assertSame([2, 3], $this->enqueuedPages(total: 9910, maxPages: 3));
    }

    public function testASinglePageTotalEnqueuesNothing(): void
    {
        self::assertSame([], $this->enqueuedPages(total: 40, maxPages: 0));
    }

    public function testAPageWithoutATotalChainsTheNextPageOnEveryPage(): void
    {
        $spider = $this->spider([
            'shop' => 'patogupirkti',
            'base_url' => 'https://www.patogupirkti.lt',
            'url_template' => '',
        ]);

        self::assertSame([3], $this->chainedPages($spider, 2, 'https://www.patogupirkti.lt/grozine-literatura?p=2'));
        self::assertSame([4], $this->chainedPages($spider, 3, 'https://www.patogupirkti.lt/grozine-literatura?p=3'));
    }

    public function testMaxPagesStopsTheChain(): void
    {
        $spider = $this->spider([
            'shop' => 'patogupirkti',
            'base_url' => 'https://www.patogupirkti.lt',
            'url_template' => '',
            'max_pages' => 2,
        ]);

        self::assertSame([], $this->chainedPages($spider, 2, 'https://www.patogupirkti.lt/grozine-literatura?p=2'));
    }

    public function testPagesEnqueuedUpfrontAreNotChainedAgain(): void
    {
        $spider = $this->spider();
        $vaga = (string) file_get_contents(__DIR__ . '/../fixtures/vaga_category_page.html');

        $first = $this->chainedPages($spider, 1, 'https://vaga.lt/knygos?limit=100&page=1', $vaga);
        self::assertNotEmpty($first, 'page 1 with a total enqueues the remaining pages');
        self::assertSame([], $this->chainedPages($spider, 2, 'https://vaga.lt/knygos?limit=100&page=2', $vaga));
    }

    public function testAPaddedHrefIsTheSameLinkAsItsCleanTwin(): void
    {
        $html = '<html><body>'
            . '<a href="/atmosfera ">padded</a>'
            . '<a href="/atmosfera">clean</a>'
            . '<a href=" /kitas">leading</a>'
            . '<a href="https://elsewhere.test/x">external</a>'
            . '<a href="/atmosfera#reviews">fragment</a>'
            . '</body></html>';

        $spider = $this->spider([
            'strategy' => 'full_crawl',
        ]);
        $request = new Request('GET', 'https://vaga.lt/', $spider->parse(...));
        $response = new Response(new \Nyholm\Psr7\Response(200, [], $html), $request);

        $method = (new ReflectionClass($spider))->getMethod('internalLinks');
        $links = $method->invoke($spider, $response, 'https://vaga.lt');

        self::assertSame([
            'https://vaga.lt/atmosfera',
            'https://vaga.lt/kitas',
        ], $links);
    }

    public function testSitemapEmitsEachUniqueUrlOnce(): void
    {
        $xml = (string) file_get_contents(__DIR__ . '/../fixtures/vaga_sitemap.xml');
        $spider = $this->spider([
            'strategy' => 'sitemap',
        ]);

        $request = new Request('GET', 'https://vaga.lt/sitemap.xml', $spider->parse(...));
        $response = new Response(new \Nyholm\Psr7\Response(200, [], $xml), $request);

        $urls = [];
        foreach ($spider->parseSitemap($response) as $result) {
            $value = $result->value();
            if ($value instanceof ItemInterface) {
                $urls[] = Typed::string($value->get('url'));
                self::assertSame('sitemap', $value->get('source'));
            }
        }

        self::assertSame($urls, array_values(array_unique($urls)), 'no duplicates emitted');
        self::assertNotEmpty($urls);
    }

    public function testIbibliotekaAsksForEveryPageFromTheFirstOne(): void
    {
        $seed = IbibliotekaApiUrls::buildSeedUrls(2027, 2028, 100)[0];
        $body = json_encode([
            'totalHits' => 250,
            'results' => [
                'content' => [[
                    'id' => '7',
                    'titleView' => 'T',
                ]],
            ],
        ], JSON_THROW_ON_ERROR);

        self::assertSame(
            ['https://ibiblioteka.lt/metis-api/bibliographic-records/public/7', 100, 200],
            $this->ibiblioteka($seed, $body, []),
        );
        self::assertSame(
            ['https://ibiblioteka.lt/metis-api/bibliographic-records/public/7', 100],
            $this->ibiblioteka($seed, $body, [
                'max_pages' => 2,
            ]),
        );
    }

    /**
     * @param array<string, int|string> $context
     */
    private function spider(array $context = []): DiscoverSpider
    {
        $spider = new DiscoverSpider();
        $spider->withContext($context + [
            'shop' => 'vaga',
            'strategy' => 'categories',
            'base_url' => 'https://vaga.lt',
            'url_template' => 'https://vaga.lt/knygos?limit=100&page={page}',
            'page_size' => 100,
        ]);

        return $spider;
    }

    /**
     * @param array<mixed> $products
     * @return list<array<string, mixed>>
     */
    private function emit(DiscoverSpider $spider, array $products): array
    {
        $method = (new ReflectionClass($spider))->getMethod('emitProducts');
        $out = [];
        foreach ($this->results($method->invoke($spider, $products)) as $result) {
            $value = $result->value();
            if ($value instanceof ItemInterface) {
                $out[] = Typed::map($value->all());
            }
        }

        return $out;
    }

    /**
     * @return list<ParseResult>
     */
    private function results(mixed $generator): array
    {
        self::assertIsIterable($generator);
        $results = [];
        foreach ($generator as $result) {
            self::assertInstanceOf(ParseResult::class, $result);
            $results[] = $result;
        }

        return $results;
    }

    /**
     * @return int[]
     */
    private function enqueuedPages(int $total, int $maxPages): array
    {
        $spider = $this->spider([
            'max_pages' => $maxPages,
        ]);
        $method = (new ReflectionClass($spider))->getMethod('enqueueRemainingPages');
        $pages = [];
        foreach ($this->results($method->invoke($spider, $total)) as $result) {
            $value = $result->value();
            if ($value instanceof Request) {
                parse_str((string) parse_url($value->getUri(), PHP_URL_QUERY), $query);
                $pages[] = (int) ($query['page'] ?? 0);
            }
        }

        return $pages;
    }

    /**
     * @return list<int>
     */
    private function chainedPages(DiscoverSpider $spider, int $page, string $url, ?string $body = null): array
    {
        $body ??= (string) file_get_contents(__DIR__ . '/../fixtures/patogupirkti/category_page.html');
        $request = new Request('GET', $url, $spider->parse(...), [
            'page' => $page,
        ]);
        $response = new Response(new \Nyholm\Psr7\Response(200, [], $body), $request);

        $pages = [];
        foreach ($spider->parseCategories($response) as $result) {
            $value = $result->value();
            if ($value instanceof Request) {
                parse_str((string) parse_url($value->getUri(), PHP_URL_QUERY), $query);
                $pages[] = (int) ($query['page'] ?? $query['p'] ?? 0);
            }
        }

        return $pages;
    }

    /**
     * @param array<string, int> $context
     * @return list<int|string> saved URLs, then the offsets still to fetch
     */
    private function ibiblioteka(string $url, string $body, array $context): array
    {
        $spider = $this->spider([
            'shop' => 'ibiblioteka',
            'strategy' => 'ibiblioteka_api',
        ] + $context);
        $request = new Request('POST', $url, $spider->parseIbiblioteka(...), [
            'page' => 1,
        ]);
        $out = [];
        foreach ($spider->parseIbiblioteka(new Response(new PsrResponse(200, [], $body), $request)) as $result) {
            $value = $result->value();
            $out[] = $value instanceof ItemInterface
                ? Typed::string($value->get('url'))
                : IbibliotekaApiUrls::parseParams($value->getUri())[0];
        }

        return $out;
    }
}
