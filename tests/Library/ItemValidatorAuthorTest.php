<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Crawler\ItemValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ItemValidatorAuthorTest extends TestCase
{
    #[DataProvider('authors')]
    public function test_a_no_author_placeholder_is_not_an_author(string $author, ?string $expected): void
    {
        $result = ItemValidator::apply(
            ['title' => 'Sinopsė', 'author' => $author, 'price' => '5.00'],
            'https://www.pegasas.lt/sinopse-1',
        );

        self::assertNull($result['reject']);
        self::assertSame($expected, $result['item']['author'] ?? null);
    }

    public static function authors(): array
    {
        return [
            'pegasas' => ['Nėra Autoriaus', null],
            'vaga' => [' Nėra autoriaus ', null],
            'without diacritics' => ['Nera autoriaus', null],
            'after a real author' => ['Haruki Murakami, Nėra Autoriaus', 'Haruki Murakami'],
            'before a real author' => ['Nėra autoriaus, Haruki Murakami', 'Haruki Murakami'],
            'several real authors are untouched' => ['Jonas  Jonaitis,Ona Onaitė', 'Jonas  Jonaitis,Ona Onaitė'],
            'collective is kept' => ['Autorių kolektyvas', 'Autorių kolektyvas'],
            'real author' => ['Antanas Škėma', 'Antanas Škėma'],
        ];
    }
}
