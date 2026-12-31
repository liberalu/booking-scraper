<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Ibiblioteka\Unimarc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UnimarcTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, ?string}>
     */
    public static function originalTitles(): iterable
    {
        yield 'translated from' => [['305|a=Versta iš: The dream of Rome'], 'The dream of Rome'];
        yield 'a space before the colon' => [['304|a=Versta iš : Leadership'], 'Leadership'];
        yield 'abbreviated' => [['304|a=Orig. antr.: Zero limits'], 'Zero limits'];
        yield 'in full' => [['305|a=Originalo antraštė: Dune Messiah ; Children of Dune'], 'Dune Messiah ; Children of Dune'];
        yield 'a dropped character' => [["305|a=Orig. antr.: Summer \u{a0} Tiffany's "], "Summer Tiffany's"];
        yield 'the note before the uniform title' => [
            ['304|a=Orig. antr.: The easy-care expert', '500|3=X|a=Easy-care expert|m=vertimas į lietuvių k.'],
            'The easy-care expert',
        ];
        yield 'only a uniform title' => [['500|a=Oceanology|m=vertimas į lietuvių k.'], 'Oceanology'];
        yield 'a uniform title of no translation' => [['500|a=Biblija'], null];
        yield 'an original edition' => [['305|a=Orig. išl.: Wien : C.A. Hartleben, 1858'], null];
        yield 'another note' => [['304|a=Antraštė iš antraštinio ekrano'], null];
        yield 'the same words elsewhere' => [['330|a=Versta iš: ne čia'], null];
        yield 'nothing' => [[], null];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('originalTitles')]
    public function testOriginalTitle(array $lines, ?string $expected): void
    {
        self::assertSame($expected, $this->record($lines)->originalTitle());
    }

    /**
     * @return iterable<string, array{list<string>, ?string}>
     */
    public static function bindings(): iterable
    {
        yield 'bound' => [['010|a=978-609-494-316-4|b=įr.'], 'hardcover'];
        yield 'without an isbn' => [['010|b=Įr.'], 'hardcover'];
        yield 'in brackets' => [['010|a=1|b=(įr.):'], 'hardcover'];
        yield 'unmarked' => [['010|a=1'], null];
        yield 'a copy' => [['010|a=1|b=originalo kopija'], null];
        yield 'another word' => [['010|a=1|b=įrašas'], null];
        yield 'both editions in one record' => [['010|a=1|b=įr.', '010|a=2'], null];
        yield 'nothing' => [[], null];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('bindings')]
    public function testBinding(array $lines, ?string $expected): void
    {
        self::assertSame($expected, $this->record($lines)->binding());
    }

    /**
     * @return iterable<string, array{list<string>, ?string}>
     */
    public static function producers(): iterable
    {
        yield 'a talking book' => [['210|e=Vilnius|g=Lietuvos aklųjų biblioteka|h=2022'], 'Lietuvos aklųjų biblioteka'];
        yield 'only a printer' => [['210|d=2006|e=Kaunas|g=Spindulys'], null];
        yield 'a publisher and a producer' => [['210|c=Briedis|g=Petro ofsetas|h=2020'], null];
        yield 'neither' => [['210|a=Vilnius|d=1997'], null];
        yield 'nothing' => [[], null];
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('producers')]
    public function testProducer(array $lines, ?string $expected): void
    {
        self::assertSame($expected, $this->record($lines)->producer());
    }

    /**
     * @param list<string> $lines
     */
    #[DataProvider('parentCodes')]
    public function testParentCode(array $lines, ?string $expected): void
    {
        self::assertSame($expected, $this->record($lines)->parentCode());
    }

    /**
     * @return iterable<string, array{list<string>, ?string}>
     */
    public static function parentCodes(): iterable
    {
        yield 'a volume' => [['461|1>001=C1B0000033152|1>200=|v=T. 5'], 'C1B0000033152'];
        yield 'after another field' => [['461|1>200=|v=T. 5|1>001=LNB00182F88'], 'LNB00182F88'];
        yield 'only the volume number' => [['461|1>200=|v=001'], null];
        yield 'a series' => [['410|1>001=C306C1610000046061'], null];
        yield 'nothing' => [[], null];
    }

    public function testAFieldOfALinkedRecordIsNotTheBooksOwn(): void
    {
        self::assertNull($this->record(['461|1>210=|g=Spaustuvė|h=2020'])->producer());
    }

    public function testTheLanguagesTheApiCannotName(): void
    {
        $record = $this->record(['101|a=eng|a=cze|a=lit#|c=dut|c=rus', '101|a=slo', '102|a=cze']);

        self::assertSame(['čekų', 'lietuvių', 'slovakų'], $record->unnamedLanguages());
        self::assertSame(['olandų'], $record->unnamedOriginalLanguages());
        self::assertSame([], $this->record([])->unnamedLanguages());
    }

    public function testTheTextIsTheWholeRecordLineByLine(): void
    {
        self::assertSame(
            "010  \$a978-609-494-316-4 \$bįr.\n210  \$cBriedis",
            $this->record(['010|a=978-609-494-316-4|b=įr.', '210|c=Briedis'])->text,
        );
        self::assertNull(Unimarc::from(null)->text);
        self::assertNull(Unimarc::from([
            'htmlLines' => 'ne',
        ])->text);
    }

    /**
     * @param list<string> $lines "tag|code=value|code>tag of a linked record=value|…"
     */
    private function record(array $lines): Unimarc
    {
        return Unimarc::from([
            'htmlLines' => array_map(static function (string $line): array {
                $parts = explode('|', $line);
                $fragments = [
                    self::fragment('field', array_shift($parts)),
                    self::fragment('indicator', ' '),
                    self::fragment('indicator', ' '),
                ];
                foreach ($parts as $part) {
                    [$code, $value] = explode('=', $part, 2);
                    [$code, $linkedTag] = [...explode('>', $code, 2), null];
                    $fragments[] = self::fragment('subfield', "\${$code}");
                    if ($linkedTag !== null) {
                        $fragments[] = self::fragment('field', $linkedTag);
                    }
                    $fragments[] = self::fragment('text', $value);
                    $fragments[] = self::fragment('spacing', ' ');
                }

                return [
                    'htmlFragments' => $fragments,
                ];
            }, $lines),
        ]);
    }

    /**
     * @return array{style: string, text: string}
     */
    private static function fragment(string $style, string $text): array
    {
        return [
            'style' => "unimarc-{$style}",
            'text' => $text,
        ];
    }
}
