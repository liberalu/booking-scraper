<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Parsers\Html;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

final class ParserHtmlTest extends TestCase
{
    public function testTextDecodesAndTrimsButKeepsInnerWhitespace(): void
    {
        self::assertSame("Tomo  \u{201E}Ž\u{201C} 'x'", Html::text("&nbsp; Tomo  &bdquo;&Zcaron;&ldquo; &apos;x&#039;\n\u{A0}"));
        self::assertNull(Html::text('&nbsp;'));
        self::assertNull(Html::text(5));
    }

    public function testSingleLineFoldsWhitespace(): void
    {
        self::assertSame("Tomo \u{17D} 'x'", Html::singleLine(" Tomo&nbsp;\n &Zcaron; &apos;x&#039; "));
        self::assertNull(Html::singleLine(" \n "));
        self::assertNull(Html::singleLine(null));
    }

    public function testNodeText(): void
    {
        $page = new Crawler('<p> Knyga </p><b> </b>');

        self::assertSame('Knyga', Html::nodeText($page->filterXPath('//p')));
        self::assertNull(Html::nodeText($page->filterXPath('//b')));
        self::assertNull(Html::nodeText($page->filterXPath('//i')));
    }

    public function testMetaContentReadsTheNamedProperty(): void
    {
        $html = '<meta property="og:type" content="book"><META name="x" property=\'og:title\' content=\'A &amp;  B\'>';

        self::assertSame('A & B', Html::metaContent($html, 'og:title'));
        self::assertNull(Html::metaContent($html, 'og:image'));
    }

    public function testFirstGroup(): void
    {
        self::assertSame('120', Html::firstGroup('/Puslapiai:([^<]+)/', 'Puslapiai: 120 <br>'));
        self::assertNull(Html::firstGroup('/Metai:(\d+)/', 'Puslapiai: 120'));
        self::assertSame(120, Html::firstInteger('/Puslapiai:([^<]+)/', 'Puslapiai: 120 <br>'));
        self::assertNull(Html::firstInteger('/Metai:(\d+)/', 'Puslapiai: 120'));
    }
}
