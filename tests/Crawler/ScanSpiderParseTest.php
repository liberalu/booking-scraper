<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\ScanSpider;
use LogicException;
use Nyholm\Psr7\Response as PsrResponse;
use PHPUnit\Framework\TestCase;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\ItemPipeline\ItemInterface;

final class ScanSpiderParseTest extends TestCase
{
    public function test_a_vaga_page_fetched_under_an_alias_carries_its_canonical_url(): void
    {
        $html = (string) file_get_contents(__DIR__.'/../fixtures/vaga_product_page.html');

        $items = $this->parse('https://vaga.lt/grozine-literatura/romanai/sirdies-kauleliai', 200, $html);

        self::assertCount(1, $items);
        self::assertSame('book', $items[0]['kind']);
        self::assertSame('https://vaga.lt/sirdies-kauleliai', $items[0]['canonical_url']);
    }

    public function test_a_page_fetched_under_its_canonical_url_declares_nothing(): void
    {
        $html = (string) file_get_contents(__DIR__.'/../fixtures/vaga_product_page.html');

        $items = $this->parse('https://vaga.lt/sirdies-kauleliai', 200, $html);

        self::assertArrayNotHasKey('canonical_url', $items[0]);
    }

    public function test_a_vanished_page_becomes_an_unreachable_item(): void
    {
        $items = $this->parse('https://vaga.lt/gone-book', 404, '<html>Not found</html>');

        self::assertSame([['kind' => 'unreachable', 'url' => 'https://vaga.lt/gone-book', 'http_status' => 404]], $items);
    }

    public function test_a_server_error_is_transient_and_records_nothing(): void
    {
        self::assertSame([], $this->parse('https://vaga.lt/flaky-book', 503, ''));
    }

    /** @return list<array<string, mixed>> */
    private function parse(string $url, int $status, string $body): array
    {
        $spider = new ScanSpider;
        $spider->withContext(['shop' => 'vaga', 'urls' => [$url]]);
        $request = new Request('GET', $url, static fn (): never => throw new LogicException('unused'));
        $response = new Response(new PsrResponse($status, [], $body), $request);

        $out = [];
        foreach ($spider->parse($response) as $result) {
            $value = $result->value();
            if ($value instanceof ItemInterface) {
                $out[] = $value->all();
            }
        }

        return $out;
    }
}
