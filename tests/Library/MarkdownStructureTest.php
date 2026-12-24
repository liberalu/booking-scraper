<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Support\Markdown;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownStructureTest extends TestCase
{
    #[DataProvider('conversions')]
    public function testConvertsHtmlToMarkdown(string $html, string $expected): void
    {
        self::assertSame($expected, Markdown::fromHtml($html));
    }

    public static function conversions(): Iterator
    {
        yield 'plain text is trimmed and never escaped' => ["  2 * 3 = 6, žr. a_b \n", '2 * 3 = 6, žr. a_b'];
        yield 'text before a paragraph' => ['Įvadas<p>Tekstas</p>', "Įvadas\n\nTekstas"];
        yield 'text after a paragraph' => ['<p>Tekstas</p>pabaiga', "Tekstas\n\npabaiga"];
        yield 'text after a heading' => ['<h2>Skyrius</h2>tekstas', "## Skyrius\n\ntekstas"];
        yield 'text after a list' => ['<ul><li>a</li><li>b</li></ul>tekstas', "* a\n* b\n\ntekstas"];
        yield 'text after a quote' => ['<blockquote>a</blockquote>tekstas', "> a\n\ntekstas"];
        yield 'text after a table' => [
            '<table><tr><th>Metai</th><th>Kaina</th></tr><tr><td>2024</td><td>9</td></tr></table>tekstas',
            "| Metai | Kaina |\n| --- | --- |\n| 2024 | 9 |\n\ntekstas",
        ];
        yield 'table with a header row only' => ['<table><tr><td>Metai</td></tr></table>', "| Metai |\n| --- |"];
        yield 'one blank line between quoted paragraphs' => [
            '<blockquote><p>a</p><p>b</p></blockquote>',
            "> a\n>\n> b",
        ];
        yield 'spaces inside bold move outside the markers' => ['žodis<b> tamsus </b>galas', 'žodis **tamsus** galas'];
        yield 'preformatted text drops its trailing newline' => ["<pre>a\n  b\n</pre>", "```\na\n  b\n```"];
        yield 'runs of blank lines collapse' => ["<pre>a\n\n\n\nb</pre>", "```\na\n\nb\n```"];
        yield 'unknown elements keep their content' => ['<section><center>Tekstas</center></section>', 'Tekstas'];
        yield 'blank between inline elements' => ["<p><b>a</b> <i>b</i>\n<i>c</i></p>", '**a** *b* *c*'];
        yield 'blank at the end of an inline element' => ['<p><b><i>a</i> </b>b</p>', '***a*** b'];
        yield 'blank after a break adds nothing' => ['<p>a<br> <b>b</b></p>', "a  \n**b**"];
        yield 'blank after a trailing space adds nothing' => ['<p>a <!-- x --> <b>b</b></p>', 'a **b**'];
        yield 'one blank separates only its neighbours' => ['<p><b>a</b> <b>b</b><i>c</i></p>', '**a** **b***c*'];
        yield 'blank between blocks adds nothing' => ['<div><b>a</b> <p>b</p> </div> <p>c</p>', "**a**\n\nb\n\nc"];
        yield 'list directly inside a list' => [
            '<ol><li>a</li><ol><li>b</li></ol><li>c</li></ol><ul><ul><li>d</li></ul><li>e</li></ul>',
            "1. a\n1. b\n2. c\n\n* d\n* e",
        ];
        yield 'script inside preformatted text' => ['<pre>a<b>b</b><script>x()</script><style>p{}</style>c</pre>', "```\nabc\n```"];
        yield 'scripts and styles are dropped' => ['<p>a</p><script>x()</script><style>p{}</style><p>b</p>', "a\n\nb"];
        yield 'script inside a list is no item' => ['<ul><li>a</li><script>x()</script></ul>', '* a'];
        yield 'script inside a row is no cell' => ['<table><tr><td>a</td><script>x()</script></tr></table>', "| a |\n| --- |"];
        yield 'content after a stray closing body' => ['<p>a</p></body><p>b</p>', "a\n\nb"];
        yield 'truncated Word instruction' => ['<p>Aprašymas</p><?xml:namespace', 'Aprašymas'];
        yield 'processing instruction named like a tag' => ['<p>a<?br ?>b</p>', 'ab'];
        yield 'literal bracket opening pasted head markup' => ['<head><3 knygos', '<3 knygos'];
    }

    #[DataProvider('errorModes')]
    public function testLeavesTheLibxmlStateOfTheCallerAlone(bool $internalErrors): void
    {
        $original = libxml_use_internal_errors($internalErrors);

        try {
            Markdown::fromHtml('<p>a</b><nesamas>b</p>');

            self::assertSame($internalErrors, libxml_use_internal_errors());
            self::assertSame([], libxml_get_errors());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($original);
        }
    }

    public static function errorModes(): Iterator
    {
        yield 'errors reported as warnings' => [false];
        yield 'errors collected by the caller' => [true];
    }
}
