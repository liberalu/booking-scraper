<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Crawler\FlareSolverr;
use App\Parsers\Almalittera\Parser;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class FlareSolverrTest extends TestCase
{
    public function testAJsonFeedComesBackWithoutTheBrowsersPageAroundIt(): void
    {
        $json = '{"products":[{"title":"Tyla & <b>kiti</b> &quot;x&quot;","handle":"tyla","variants":[{"sku":"000000000001110001","price":"9.99","available":true}]}]}';
        $page = '<html><head><meta name="color-scheme" content="light dark"><meta charset="utf-8"></head><body><pre>'
            . htmlspecialchars($json, ENT_NOQUOTES)
            . '</pre><div class="json-formatter-container"></div></body></html>';

        $body = $this->fetch($page);

        self::assertSame($json, $body);
        self::assertCount(1, Parser::parseCategoryPage($body)->products);
    }

    public function testAnHtmlPageIsLeftAlone(): void
    {
        $page = '<html><head><title>x</title></head><body><pre>{"a":1}</pre><p>Knyga &amp; kita</p></body></html>';

        self::assertSame($page, $this->fetch($page));
    }

    private function fetch(string $response): string
    {
        $handler = new MockHandler([
            new Response(200, [], (string) json_encode([
                'status' => 'ok',
                'session' => 's',
            ])),
            new Response(200, [], (string) json_encode([
                'status' => 'ok',
                'solution' => [
                    'status' => 200,
                    'response' => $response,
                ],
            ])),
        ]);

        return new FlareSolverr('http://fs/v1', 1000, 25, new Client([
            'handler' => HandlerStack::create($handler),
        ]))
            ->get('https://almalittera.lt/products.json')->body;
    }
}
