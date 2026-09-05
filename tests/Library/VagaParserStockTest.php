<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Vaga\Parser;
use PHPUnit\Framework\TestCase;

final class VagaParserStockTest extends TestCase
{
    /**
     * vaga.lt keeps JSON-LD availability=InStock and price=0.00 on products it
     * will not sell; the only honest signal is the hidden "Į krepšelį" button.
     */
    public function test_a_hidden_cart_button_means_not_purchasable(): void
    {
        $html = (string) file_get_contents(__DIR__.'/../fixtures/vaga_product_page.html');
        self::assertTrue(Parser::parseProductPage($html)['in_stock']);

        $hidden = str_replace('id="button-cart" class="btn btn-mega btn-lg "', 'id="button-cart" class="btn btn-mega btn-lg hidden"', $html);
        self::assertNotSame($html, $hidden);

        self::assertFalse(Parser::parseProductPage($hidden)['in_stock']);
    }
}
