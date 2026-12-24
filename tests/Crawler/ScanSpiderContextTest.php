<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\ScanSpider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RoachPHP\Http\Request;

final class ScanSpiderContextTest extends TestCase
{
    /**
     * bin/crawl starts the scan spider with only `shop` and `urls`; the base
     * URL must come from the shop's own config, not from a context key nobody
     * passes. Every roach-path scan failed on boot until 2026-09-05 for that.
     */
    public function testScanBootsFromShopAndUrlsAlone(): void
    {
        $spider = new ScanSpider();
        $spider->withContext([
            'shop' => 'vaga',
            'urls' => ['https://vaga.lt/a-book'],
        ]);

        $requests = (new ReflectionClass($spider))->getMethod('initialRequests')->invoke($spider);

        self::assertIsArray($requests);
        self::assertCount(1, $requests);
        self::assertInstanceOf(Request::class, $requests[0]);
        self::assertSame('https://vaga.lt/a-book', $requests[0]->getUri());
    }
}
