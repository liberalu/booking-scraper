<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Crawler\ItemValidator;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ItemValidatorAuthorTest extends TestCase
{
    #[DataProvider('authors')]
    public function testANoAuthorPlaceholderIsNotAnAuthor(string $author, ?string $expected): void
    {
        $result = ItemValidator::apply(
            [
                'title' => 'Sinopsė',
                'author' => $author,
                'price' => '5.00',
            ],
            'https://www.pegasas.lt/sinopse-1',
        );

        self::assertNull($result->rejection);
        self::assertSame($expected, $result->fields['author'] ?? null);
    }

    public static function authors(): Iterator
    {
        yield 'pegasas' => ['Nėra Autoriaus', null];
        yield 'vaga' => [' Nėra autoriaus ', null];
        yield 'without diacritics' => ['Nera autoriaus', null];
        yield 'after a real author' => ['Haruki Murakami, Nėra Autoriaus', 'Haruki Murakami'];
        yield 'before a real author' => ['Nėra autoriaus, Haruki Murakami', 'Haruki Murakami'];
        yield 'several real authors are untouched' => ['Jonas  Jonaitis,Ona Onaitė', 'Jonas  Jonaitis,Ona Onaitė'];
        yield 'collective is kept' => ['Autorių kolektyvas', 'Autorių kolektyvas'];
        yield 'real author' => ['Antanas Škėma', 'Antanas Škėma'];
    }
}
