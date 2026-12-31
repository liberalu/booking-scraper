<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Support\Isbn;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IsbnTest extends TestCase
{
    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function validity(): iterable
    {
        yield 'isbn-13' => ['9786090901595', true];
        yield 'isbn-13 with separators' => ['978-609-09 0159 5', true];
        yield 'isbn-13 with a 979 prefix' => ['9791032305690', true];
        yield 'isbn-13 with a wrong check digit' => ['9786090901596', false];
        yield 'ean outside the book range' => ['4006381333931', false];
        yield 'icelandic isbn-13' => ['9789979301509', true];
        yield 'isbn-13 with surrounding blanks' => ["\u{00A0}9786090901595\n", true];
        yield 'twelve digits' => ['978609090159', false];
        yield 'prefix added to a full isbn-13' => ['9789789955121', false];
        yield '979 added to a full isbn-13' => ['9799789955120', false];
        yield 'isbn-10' => ['0306406152', true];
        yield 'isbn-10 with separators' => ['9955-08-123-6', true];
        yield 'isbn-10 with check digit X' => ['080442957X', true];
        yield 'isbn-10 with check digit x' => ['080442957x', true];
        yield 'isbn-10 with a wrong check digit' => ['0306406153', false];
        yield 'isbn-10 with a wrong X' => ['030640615X', false];
        yield 'isbn-13 cut to ten digits' => ['9780123458', false];
        yield '979 isbn-13 cut to ten digits' => ['9790123450', false];
        yield 'letters' => ['not-an-isbn', false];
        yield 'empty' => ['', false];
        yield 'null' => [null, false];
    }

    #[DataProvider('validity')]
    public function testRecognisesAValidIsbn(?string $raw, bool $valid): void
    {
        self::assertSame($valid, Isbn::isValid($raw));
    }

    public function testNormalisingLeavesOneSpellingPerIsbn(): void
    {
        self::assertSame('080442957X', Isbn::normalize(" 0-8044-2957-x\u{00A0}\n"));
        self::assertSame('', Isbn::normalize(null));
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function toIsbn13(): iterable
    {
        yield 'isbn-10' => ['0306406152', '9780306406157'];
        yield 'isbn-10 with X' => ['0-8044-2957-X', '9780804429573'];
        yield 'check digit 0' => ['9955081058', '9789955081050'];
        yield 'check digit 9' => ['9955081023', '9789955081029'];
        yield 'already isbn-13' => ['978-609-090-159-5', '9786090901595'];
        yield 'isbn-13 cut to ten digits' => ['9780123458', null];
        yield '979 isbn-13 cut to ten digits' => ['9790123450', null];
        yield 'not an isbn' => ['12345', null];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
    }

    #[DataProvider('toIsbn13')]
    public function testConvertsToIsbn13(?string $raw, ?string $expected): void
    {
        self::assertSame($expected, Isbn::toIsbn13($raw));
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function toIsbn10(): iterable
    {
        yield 'isbn-13' => ['978-0-306-40615-7', '0306406152'];
        yield 'check digit X' => ['9780804429573', '080442957X'];
        yield 'check digit 0' => ['9780306406164', '0306406160'];
        yield 'already isbn-10' => ['0-306-40615-2', '0306406152'];
        yield 'lowercase x' => ['080442957x', '080442957X'];
        yield 'a 979 isbn has no isbn-10' => ['9791032305690', null];
        yield 'not an isbn' => ['12345', null];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
    }

    #[DataProvider('toIsbn10')]
    public function testConvertsToIsbn10(?string $raw, ?string $expected): void
    {
        self::assertSame($expected, Isbn::toIsbn10($raw));
    }

    #[DataProvider('operatorInput')]
    public function testAcceptsOnlyWhatIsShapedLikeAnIsbn(string $raw, ?string $expected): void
    {
        self::assertSame($expected, Isbn::parse($raw));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function operatorInput(): iterable
    {
        yield 'isbn-13' => [' 978-609-090-159-5 ', '9786090901595'];
        yield 'isbn-10' => ['080442957x', '080442957X'];
        yield 'a digit too many in front' => ['19786090901595', null];
        yield 'a digit too many at the end' => ['97860909015951', null];
    }

    #[DataProvider('printedIsbns')]
    public function testFindsTheFirstValidIsbnInText(string $text, ?string $expected): void
    {
        self::assertSame($expected, Isbn::firstIn($text));
    }

    public static function printedIsbns(): Iterator
    {
        yield 'none' => ['14x20 cm, 320 p., 2024 m.', null];
        yield 'hyphenated' => ['ISBN 978-609-427-334-6 (spausdinta), ISBN 978-609-427-333-9 (el. knyga)', '9786094273346'];
        yield 'ISBN-10 with an X' => ['Jotema, 2006 m. SBN 9955-13-058-X', '9789955130581'];
        yield 'invalid one before a valid one' => ['9789955640227 9786095020192', '9786095020192'];
        yield 'part of a longer number' => ['19786095020192', null];
    }
}
