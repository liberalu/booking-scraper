<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Support\Markdown;
use PHPUnit\Framework\TestCase;
use Tests\Support\Typed;

final class MarkdownTest extends TestCase
{
    public function testNbspTrimmingKeepsNeighbouringLatin1RangeCharactersIntact(): void
    {
        // "·" is C2 B7 and NBSP is C2 A0; a byte-wise trim on NBSP ate the C2 of "·"
        // and every vaga description with a "·" bullet failed to persist as invalid UTF-8.
        $markdown = Markdown::fromHtml("<p>jus:</p><p>\u{00A0}</p><p>\u{00B7}\u{00A0}\u{00A0} 8 paprastus</p>");

        self::assertTrue(mb_check_encoding($markdown, 'UTF-8'));
        self::assertStringContainsString("\u{00B7}", (string) $markdown);
    }

    public function testEveryDescriptionConvertsAsMarkdownifyDoes(): void
    {
        $checked = 0;
        foreach ($this->golden() as $case) {
            self::assertSame(
                $case['markdown'],
                Markdown::fromHtml($case['html']),
                "description conversion: {$case['label']}",
            );
            $checked++;
        }

        self::assertGreaterThanOrEqual(30, $checked);
    }

    public function testABreakAfterABreakKeepsTheRestOfTheParagraph(): void
    {

        self::assertSame(
            "One  \nTwo  \nThree",
            Markdown::fromHtml('<p>One<br>Two<br/>Three</p>'),
        );
    }

    public function testNonBreakingSpaceIsKeptInsideTextAndTrimmedAtEdges(): void
    {
        self::assertSame("matę \u{00A0}Alano", Markdown::fromHtml("<p>matę \u{00A0}Alano</p>"));
        self::assertSame('klydo.', Markdown::fromHtml("<p>klydo.\u{00A0}</p>"));
        self::assertNull(Markdown::fromHtml("<p>\u{00A0}</p>"));
    }

    public function testABreakShieldsATrailingNonBreakingSpace(): void
    {
        self::assertSame("a.\u{00A0}\n\nb", Markdown::fromHtml("<p>a.\u{00A0}<br></p><p>b</p>"));
        self::assertSame("a.\n\nb", Markdown::fromHtml("<p>a.\u{00A0}</p><p>b</p>"));
        self::assertSame("a.\n\nb", Markdown::fromHtml('<p>a.<br></p><p>b</p>'));
    }

    public function testLiteralAngleBracketsSurvive(): void
    {
        self::assertSame('komodos. <...> Reikia', Markdown::fromHtml('<p>komodos. <...> Reikia</p>'));
    }

    public function testPlainTextAndEmptyInputPassStraightThrough(): void
    {
        self::assertSame('just words', Markdown::fromHtml('just words'));
        self::assertNull(Markdown::fromHtml(null));
        self::assertNull(Markdown::fromHtml('   '));
        self::assertNull(Markdown::fromHtml('<p></p>'));
    }

    /**
     * @return list<array{label: string, html: string, markdown: string}>
     */
    private function golden(): array
    {
        $path = __DIR__ . '/../golden/descriptions.json';
        self::assertFileExists($path, 'run `make markdown-golden` first');

        /** @var list<array{label: string, html: string, markdown: string}> $cases */
        $cases = json_decode(Typed::file($path), true, 512, JSON_THROW_ON_ERROR);

        return $cases;
    }
}
