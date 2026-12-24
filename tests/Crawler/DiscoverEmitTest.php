<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\DiscoverSpider;
use App\Discovery\IbibliotekaApiUrls;
use GuzzleHttp\Psr7\Response as PsrResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\ItemPipeline\ItemInterface;

final class DiscoverEmitTest extends TestCase
{
    private function spider(array $context = []): DiscoverSpider
    {
        $spider = new DiscoverSpider;
        $spider->withContext($context + [
            'shop' => 'vaga',
            'strategy' => 'categories',
            'base_url' => 'https://vaga.lt',
            'url_template' => 'https://vaga.lt/knygos?limit=100&page={page}',
            'page_size' => 100,
        ]);

        return $spider;
    }

    private function emit(DiscoverSpider $spider, array $products): array
    {
        $method = (new ReflectionClass($spider))->getMethod('emitProducts');
        $out = [];
        foreach ($method->invoke($spider, $products) as $result) {

            $value = $result->value();
            if ($value instanceof ItemInterface) {
                $out[] = $value->all();
            }
        }

        return $out;
    }

    public function test_a_full_listing_row_emits_a_url_and_a_book(): void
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
        self::assertSame('A Book', $items[1]['parsed']['title']);
        self::assertSame('12.34', $items[1]['parsed']['price']);
    }

    public function test_relative_urls_are_absolutised_against_base_url(): void
    {
        $items = $this->emit($this->spider(), [[
            'url' => '/relative-book',
            'title' => 'T',
            'price' => '1.00',
        ]]);

        self::assertSame('https://vaga.lt/relative-book', $items[0]['url']);
    }

    #[DataProvider('incompleteListings')]
    public function test_incomplete_rows_still_record_the_url_but_no_book(array $product): void
    {

        $items = $this->emit($this->spider(), [$product]);

        self::assertCount(1, $items);
        self::assertSame('url', $items[0]['kind']);
    }

    public static function incompleteListings(): array
    {
        return [
            'no price' => [['url' => 'https://vaga.lt/x', 'title' => 'T', 'price' => null]],
            'no title' => [['url' => 'https://vaga.lt/x', 'title' => null, 'price' => '1.00']],
            'price missing entirely' => [['url' => 'https://vaga.lt/x', 'title' => 'T']],
        ];
    }

    public function test_known_non_book_records_the_url_but_never_a_book_row(): void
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

    public function test_a_card_that_looks_like_a_toy_records_its_url_but_no_book(): void
    {
        $items = $this->emit($this->spider(), [[
            'url' => 'https://vaga.lt/stalo-zaidimas-monopolis',
            'title' => 'Stalo žaidimas Monopolis',
            'price' => '29.99',
        ]]);

        self::assertCount(1, $items);
        self::assertSame('url', $items[0]['kind']);
    }

    public function test_a_card_typed_non_book_by_its_parser_records_its_url_but_no_book(): void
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

    public function test_a_sparse_book_card_is_still_a_book(): void
    {
        $items = $this->emit($this->spider(), [[
            'url' => 'https://vaga.lt/romanas',
            'title' => 'Romanas',
            'price' => '12.00',
        ]]);

        self::assertCount(2, $items, 'a listing card without ISBN or author must not be turned away');
        self::assertSame('book', $items[1]['kind']);
    }

    public function test_rows_without_a_url_are_skipped_entirely(): void
    {
        self::assertSame([], $this->emit($this->spider(), [
            ['title' => 'No URL', 'price' => '1.00'],
            ['url' => '', 'title' => 'Empty URL', 'price' => '1.00'],
        ]));
    }

    public function test_listing_defaults_in_stock_true(): void
    {
        $items = $this->emit($this->spider(), [[
            'url' => 'https://vaga.lt/x', 'title' => 'T', 'price' => '1.00',
        ]]);

        self::assertTrue($items[1]['parsed']['in_stock']);
    }

    public function test_page_one_enqueues_every_remaining_page_upfront(): void
    {

        $pages = $this->enqueuedPages(total: 350, maxPages: 0);

        self::assertSame([2, 3, 4], $pages, 'ceil(350/100) = 4 pages');
    }

    public function test_max_pages_caps_the_upfront_enqueue(): void
    {
        self::assertSame([2, 3], $this->enqueuedPages(total: 9910, maxPages: 3));
    }

    public function test_a_single_page_total_enqueues_nothing(): void
    {
        self::assertSame([], $this->enqueuedPages(total: 40, maxPages: 0));
    }

    private function enqueuedPages(int $total, int $maxPages): array
    {
        $spider = $this->spider(['max_pages' => $maxPages]);
        $method = (new ReflectionClass($spider))->getMethod('enqueueRemainingPages');
        $pages = [];
        foreach ($method->invoke($spider, $total) as $result) {

            $value = $result->value();
            if ($value instanceof Request) {
                parse_str((string) parse_url($value->getUri(), PHP_URL_QUERY), $query);
                $pages[] = (int) ($query['page'] ?? 0);
            }
        }

        return $pages;
    }

    public function test_a_page_without_a_total_chains_the_next_page_on_every_page(): void
    {
        $spider = $this->spider(['shop' => 'patogupirkti', 'base_url' => 'https://www.patogupirkti.lt', 'url_template' => '']);

        self::assertSame([3], $this->chainedPages($spider, 2, 'https://www.patogupirkti.lt/grozine-literatura?p=2'));
        self::assertSame([4], $this->chainedPages($spider, 3, 'https://www.patogupirkti.lt/grozine-literatura?p=3'));
    }

    public function test_max_pages_stops_the_chain(): void
    {
        $spider = $this->spider(['shop' => 'patogupirkti', 'base_url' => 'https://www.patogupirkti.lt', 'url_template' => '', 'max_pages' => 2]);

        self::assertSame([], $this->chainedPages($spider, 2, 'https://www.patogupirkti.lt/grozine-literatura?p=2'));
    }

    public function test_pages_enqueued_upfront_are_not_chained_again(): void
    {
        $spider = $this->spider();
        $vaga = (string) file_get_contents(__DIR__.'/../fixtures/vaga_category_page.html');

        $first = $this->chainedPages($spider, 1, 'https://vaga.lt/knygos?limit=100&page=1', $vaga);
        self::assertNotEmpty($first, 'page 1 with a total enqueues the remaining pages');
        self::assertSame([], $this->chainedPages($spider, 2, 'https://vaga.lt/knygos?limit=100&page=2', $vaga));
    }

    /** @return list<int> */
    private function chainedPages(DiscoverSpider $spider, int $page, string $url, ?string $body = null): array
    {
        $body ??= (string) file_get_contents(__DIR__.'/../fixtures/patogupirkti/category_page.html');
        $request = new Request('GET', $url, $spider->parse(...), ['page' => $page]);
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

    public function test_a_padded_href_is_the_same_link_as_its_clean_twin(): void
    {
        $html = '<html><body>'
            .'<a href="/atmosfera ">padded</a>'
            .'<a href="/atmosfera">clean</a>'
            .'<a href=" /kitas">leading</a>'
            .'<a href="https://elsewhere.test/x">external</a>'
            .'<a href="/atmosfera#reviews">fragment</a>'
            .'</body></html>';

        $spider = $this->spider(['strategy' => 'full_crawl']);
        $request = new Request('GET', 'https://vaga.lt/', $spider->parse(...));
        $response = new Response(new \Nyholm\Psr7\Response(200, [], $html), $request);

        $method = (new ReflectionClass($spider))->getMethod('internalLinks');
        $links = $method->invoke($spider, $response, 'https://vaga.lt');

        self::assertSame([
            'https://vaga.lt/atmosfera',
            'https://vaga.lt/kitas',
        ], $links);
    }

    public function test_sitemap_emits_each_unique_url_once(): void
    {
        $xml = (string) file_get_contents(__DIR__.'/../fixtures/vaga_sitemap.xml');
        $spider = $this->spider(['strategy' => 'sitemap']);

        $request = new Request('GET', 'https://vaga.lt/sitemap.xml', $spider->parse(...));
        $response = new Response(new \Nyholm\Psr7\Response(200, [], $xml), $request);

        $urls = [];
        foreach ($spider->parseSitemap($response) as $result) {
            $value = $result->value();
            if ($value instanceof ItemInterface) {
                $urls[] = $value->get('url');
                self::assertSame('sitemap', $value->get('source'));
            }
        }

        self::assertSame($urls, array_values(array_unique($urls)), 'no duplicates emitted');
        self::assertNotEmpty($urls);
    }

    public function test_ibiblioteka_asks_for_every_page_from_the_first_one(): void
    {
        $seed = IbibliotekaApiUrls::buildSeedUrls(2027, 2028, 100)[0];
        $body = json_encode(['totalHits' => 250, 'results' => ['content' => [['id' => '7', 'titleView' => 'T']]]]);

        self::assertSame(
            ['https://ibiblioteka.lt/metis-api/bibliographic-records/public/7', 100, 200],
            $this->ibiblioteka($seed, $body, []),
        );
        self::assertSame(
            ['https://ibiblioteka.lt/metis-api/bibliographic-records/public/7', 100],
            $this->ibiblioteka($seed, $body, ['max_pages' => 2]),
        );
    }

    /** @return list<int|string> saved URLs, then the offsets still to fetch */
    private function ibiblioteka(string $url, string $body, array $context): array
    {
        $spider = $this->spider(['shop' => 'ibiblioteka', 'strategy' => 'ibiblioteka_api'] + $context);
        $request = new Request('POST', $url, $spider->parseIbiblioteka(...), ['page' => 1]);
        $out = [];
        foreach ($spider->parseIbiblioteka(new Response(new PsrResponse(200, [], $body), $request)) as $result) {
            $value = $result->value();
            $out[] = $value instanceof ItemInterface
                ? $value->get('url')
                : IbibliotekaApiUrls::parseParams($value->getUri())[0];
        }

        return $out;
    }
}
