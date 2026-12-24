<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Support\CoverType;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CoverTypeTest extends TestCase
{
    #[DataProvider('coverTypes')]
    public function testToFormat(?string $coverType, ?string $expected): void
    {
        self::assertSame($expected, CoverType::toFormat($coverType));
    }

    /**
     * @return Iterator<string, array{string|null, string|null}>
     */
    public static function coverTypes(): Iterator
    {
        yield 'null' => [null, null];
        yield 'empty' => ['', null];
        yield 'blank' => ['  ', null];
        yield 'unknown' => ['Spiralė', null];
        yield 'canonical in any case' => ['EBOOK', 'ebook'];
        yield 'canonical after a comma and a space' => ['Spiralė, paperback ', 'paperback'];
        yield 'hard' => ['Kietas', 'hardcover'];
        yield 'half-hard' => ['Puskietis', 'hardcover'];
        yield 'half-hard, plural' => ['Puskiečiai viršeliai', 'hardcover'];
        yield 'misspelt hard' => ['Keti viršeliai', 'hardcover'];
        yield 'the misspelling inside a word' => ['Raketinis', null];
        yield 'the misspelling after a letter that has no plain form' => ['Rałketi', null];
        yield 'soft' => ['Minkštas viršelis', 'paperback'];
        yield 'soft in capitals' => ['MINKŠTAS VIRŠELIS', 'paperback'];
        yield 'first known segment wins' => ['Minkšti, kieti', 'paperback'];
        yield 'dimensions' => ['17x24', null];
        yield 'dimensions with a unit' => ['170 × 205 mm', null];
        yield 'dimensions before a cover' => ['17x24 cm, kietas', 'hardcover'];
    }
}
