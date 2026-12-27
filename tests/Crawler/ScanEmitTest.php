<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\CrawlerContext;
use App\Crawler\IssueBuffer;
use App\Crawler\ItemValidator;
use App\Crawler\ScanSpider;
use PHPUnit\Framework\TestCase;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\ItemPipeline\ItemInterface;
use Tests\Support\Typed;

final class ScanEmitTest extends TestCase
{
    public function testAPageWithoutATitleThatTheParserRejectsIsANonProductNotSilence(): void
    {
        $items = $this->parse('pegasas', 'https://www.pegasas.lt', 'https://www.pegasas.lt/some-book-123', '<html><body>PWA shell</body></html>');

        self::assertCount(1, $items);
        self::assertSame('non_product', $items[0]['kind']);
        self::assertSame('https://www.pegasas.lt/some-book-123', $items[0]['url']);
        self::assertSame([[
            'key' => 'pwa_shell_no_data',
            'points' => 0,
        ]], $items[0]['book_score_reasons']);
    }

    public function testAPegasasScanLeavesThePriceToTheListing(): void
    {
        $body = (string) file_get_contents(__DIR__ . '/../fixtures/pegasas_graphql_category.json');
        $items = $this->parse('pegasas', 'https://www.pegasas.lt', 'https://www.pegasas.lt/some-book-123', $body);

        self::assertCount(1, $items);
        $parsed = Typed::map($items[0]['parsed']);
        self::assertNotEmpty($parsed['title']);
        self::assertArrayNotHasKey('price', $parsed);
        self::assertArrayNotHasKey('price_original', $parsed);

        $issues = new IssueBuffer();
        ItemValidator::apply($parsed, 'https://www.pegasas.lt/some-book-123', issues: $issues);
        self::assertNotContains('missing_price', array_column($issues->drain(), 'issue'));
    }

    public function testATitledPageTheClassifierRejectsIsANonProduct(): void
    {
        $body = (string) file_get_contents(__DIR__ . '/../fixtures/humanitas/product_without_book_info.html');
        $items = $this->parse('humanitas', 'https://www.humanitas.lt', 'https://www.humanitas.lt/produktas/x', $body);

        self::assertCount(1, $items);
        self::assertSame('non_product', $items[0]['kind']);
        self::assertNotEmpty($items[0]['book_score_reasons']);
    }

    public function testABookPageIsABook(): void
    {
        $body = (string) file_get_contents(__DIR__ . '/../fixtures/vaga_product_page.html');
        $items = $this->parse('vaga', 'https://vaga.lt', 'https://vaga.lt/a-book', $body);

        self::assertCount(1, $items);
        self::assertSame('book', $items[0]['kind']);
        self::assertNotEmpty(Typed::array($items[0]['parsed'])['title']);
    }

    public function testAMultiVolumeLibraryRecordAlsoGivesItsVolumesUrls(): void
    {
        $base = 'https://ibiblioteka.lt/metis-api/bibliographic-records/public/';
        $items = $this->parse('ibiblioteka', 'https://ibiblioteka.lt', $base . '104056', json_encode([
            'title' => 'Lietuvių tautos istorija',
            'multipart' => true,
            'parts' => [[
                'id' => '104057',
            ], [
                'id' => '2087731',
            ]],
        ], JSON_THROW_ON_ERROR));

        self::assertSame(['canonical', 'url', 'url'], array_column($items, 'kind'));
        self::assertSame([$base . '104056', $base . '104057', $base . '2087731'], array_column($items, 'url'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parse(string $shop, string $baseUrl, string $url, string $body): array
    {
        $spider = new ScanSpider(new CrawlerContext(new IssueBuffer()));
        $spider->withContext([
            'shop' => $shop,
            'base_url' => $baseUrl,
            'urls' => [$url],
        ]);

        $request = new Request('GET', $url, $spider->parse(...));
        $response = new Response(new \Nyholm\Psr7\Response(200, [], $body), $request);

        $items = [];
        foreach ($spider->parse($response) as $result) {
            $value = $result->value();
            if ($value instanceof ItemInterface) {
                $items[] = Typed::map($value->all());
            }
        }

        return $items;
    }
}
