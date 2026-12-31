<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Crawler\IssueBuffer;
use App\Crawler\ItemValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StderrCapture;

final class ItemValidatorTest extends TestCase
{
    private const string URL = 'https://shop.test/knyga';

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function prices(): iterable
    {
        yield 'integer' => [12, '12'];
        yield 'float' => [9.99, '9.99'];
        yield 'text' => ['9.99', '9.99'];
        yield 'surrounding whitespace' => [" 12.50\n", '12.50'];
        yield 'leading decimal point' => ['.5', '.5'];
    }

    #[DataProvider('prices')]
    public function testAcceptsAPrice(mixed $raw, string $price): void
    {
        [$item, $reject, $issues] = $this->validate([
            'price' => $raw,
        ]);

        self::assertNull($reject);
        self::assertSame($price, $item['price']);
        self::assertSame([], $issues);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function unreadablePrices(): iterable
    {
        yield 'currency before' => ['EUR 12', 'EUR 12'];
        yield 'currency after' => ['12 EUR', '12 EUR'];
        yield 'decimal comma' => ['12,50', '12,50'];
        yield 'empty' => ['', ''];
        yield 'boolean' => [true, 'true'];
        yield 'list' => [[12], '[12]'];
    }

    #[DataProvider('unreadablePrices')]
    public function testRejectsAnUnreadablePrice(mixed $raw, string $shown): void
    {
        [, $reject, $issues] = $this->validate([
            'price' => $raw,
        ]);

        self::assertSame("Invalid price: {$shown}", $reject);
        self::assertSame([['invalid_price', 'price', $shown === '' ? null : $shown]], $issues);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<array{string, string, string|null}>}>
     */
    public static function priceAnomalies(): iterable
    {
        yield 'free audiobook' => [[
            'price' => '0',
            'type' => 'audio',
        ], []];
        yield 'zero for a paper book' => [[
            'price' => '0',
            'type' => 'book',
        ], [['zero_price', 'price', '0']]];
        yield 'no price' => [[
            'price' => null,
        ], [['missing_price', 'price', null]]];
        yield 'no price and out of stock' => [[
            'price' => null,
            'in_stock' => false,
        ], []];
        yield 'no price beside an original one' => [[
            'price' => null,
            'price_original' => '5',
            'in_stock' => false,
        ], []];
        yield 'zero' => [[
            'price' => '0.00',
        ], [['zero_price', 'price', '0.00']]];
        yield 'zero and out of stock' => [[
            'price' => '0.00',
            'in_stock' => false,
        ], []];
        yield 'above the original' => [[
            'price' => '10.00',
            'price_original' => '9.50',
        ], [['price_higher_than_original', 'price', '10.00>9.50']]];
        yield 'equal to the original' => [[
            'price' => '10.0',
            'price_original' => '10.00',
        ], []];
        yield 'below the original' => [[
            'price' => '9.50',
            'price_original' => '10.00',
        ], []];
        yield 'original of zero' => [[
            'price' => '9.50',
            'price_original' => '0',
        ], []];
        yield 'original below one' => [[
            'price' => '0.90',
            'price_original' => '0.50',
        ], [['price_higher_than_original', 'price', '0.90>0.50']]];
    }

    /**
     * @param array<string, mixed> $prices
     * @param list<array{string, string, string|null}> $expected
     */
    #[DataProvider('priceAnomalies')]
    public function testReportsPriceAnomalies(array $prices, array $expected): void
    {
        [, $reject, $issues] = $this->validate($prices);

        self::assertNull($reject);
        self::assertSame($expected, $issues);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, list<array{string, string, string|null}>}>
     */
    public static function years(): iterable
    {
        yield 'oldest accepted' => [[
            'year' => '1800',
        ], [
            'year' => 1800,
        ], []];
        yield 'newest accepted' => [[
            'year' => 2030,
        ], [
            'year' => 2030,
        ], []];
        yield 'too old' => [[
            'year' => 1799,
        ], [
            'year' => null,
        ], [['invalid_year', 'year', '1799']]];
        yield 'too new' => [[
            'year' => 2031,
        ], [
            'year' => null,
        ], [['invalid_year', 'year', '2031']]];
        yield 'text year leaves the pages alone' => [[
            'year' => 'apie',
            'pages' => 1999,
        ], [
            'year' => null,
            'pages' => 1999,
        ], [['invalid_year', 'year', 'apie']]];
        yield 'swapped with pages' => [[
            'year' => 320,
            'pages' => '1999',
        ], [
            'year' => 1999,
            'pages' => 320,
        ], [['year_pages_swap', 'year', '320']]];
        yield 'swapped with the oldest year' => [[
            'year' => 320,
            'pages' => 1800,
        ], [
            'year' => 1800,
            'pages' => 320,
        ], [['year_pages_swap', 'year', '320']]];
        yield 'swapped with the newest year' => [[
            'year' => 320,
            'pages' => 2030,
        ], [
            'year' => 2030,
            'pages' => 320,
        ], [['year_pages_swap', 'year', '320']]];
        yield 'swapped with the pages property' => [[
            'year' => 320,
            'properties' => [
                'pages' => '1999',
            ],
        ], [
            'year' => 1999,
            'properties' => [
                'pages' => 320,
            ],
        ], [['year_pages_swap', 'year', '320']]];
        yield 'swapped with pages beside other properties' => [[
            'year' => 320,
            'pages' => 1999,
            'properties' => [
                'cover' => 'kieti',
            ],
        ], [
            'year' => 1999,
            'pages' => 320,
            'properties' => [
                'cover' => 'kieti',
            ],
        ], [['year_pages_swap', 'year', '320']]];
        yield 'pages are not a year either' => [[
            'year' => 320,
            'pages' => 250,
        ], [
            'year' => null,
            'pages' => 250,
        ], [['invalid_year', 'year', '320']]];
        yield 'pages are not a number' => [[
            'year' => 320,
            'pages' => '1999 psl.',
        ], [
            'year' => null,
            'pages' => '1999 psl.',
        ], [['invalid_year', 'year', '320']]];
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $expected
     * @param list<array{string, string, string|null}> $expectedIssues
     */
    #[DataProvider('years')]
    public function testNormalisesTheYear(array $fields, array $expected, array $expectedIssues): void
    {
        [$item, $reject, $issues] = $this->validate($fields + [
            'price' => 5,
        ]);

        self::assertNull($reject);
        self::assertSame($expected, array_intersect_key($item, $expected));
        self::assertSame($expectedIssues, $issues);
    }

    /**
     * @return iterable<string, array{mixed, string|null, list<array{string, string, string|null}>}>
     */
    public static function isbns(): iterable
    {
        yield 'text with separators' => ['978-609-090-159-5', '9786090901595', []];
        yield 'number' => [9786090901595, '9786090901595', []];
        yield 'invalid number' => [123, null, [['invalid_isbn', 'isbn', '123']]];
        yield 'fraction' => [1.5, null, [['invalid_isbn', 'isbn', '1.5']]];
        yield 'boolean' => [false, null, [['invalid_isbn', 'isbn', 'false']]];
        yield 'list' => [['9786090901595'], null, [['invalid_isbn', 'isbn', '["9786090901595"]']]];
    }

    /**
     * @param list<array{string, string, string|null}> $expectedIssues
     */
    #[DataProvider('isbns')]
    public function testNormalisesTheIsbn(mixed $raw, ?string $isbn, array $expectedIssues): void
    {
        [$item, , $issues] = $this->validate([
            'price' => 5,
            'isbn' => $raw,
        ]);

        self::assertSame($isbn, $item['isbn']);
        self::assertSame($expectedIssues, $issues);
    }

    /**
     * @return iterable<string, array{string, list<array{string, string, string|null}>}>
     */
    public static function titles(): iterable
    {
        yield 'one accented letter' => ['Ė', [['suspicious_title', 'title', 'Ė']]];
        yield 'two letters' => ['Aš', []];
        yield '300 letters' => [str_repeat('ė', 300), []];
        yield '301 letters' => [str_repeat('ė', 301), [['suspicious_title', 'title', 'len=301']]];
        yield 'markup, reported up to 100 letters' => [
            '<b>' . str_repeat('ė', 98),
            [['html_in_text', 'title', '<b>' . str_repeat('ė', 97)]],
        ];
    }

    /**
     * @param list<array{string, string, string|null}> $expectedIssues
     */
    #[DataProvider('titles')]
    public function testReportsSuspiciousTitles(string $title, array $expectedIssues): void
    {
        [$item, $reject, $issues] = $this->validate([
            'price' => 5,
            'title' => $title,
        ]);

        self::assertNull($reject);
        self::assertSame($title, $item['title']);
        self::assertSame($expectedIssues, $issues);
    }

    public function testChecksEveryAttributeAgainstTheSchema(): void
    {
        [, $reject, $issues] = $this->validate([
            'price' => 5,
            'properties' => [
                'be rakto',
                'svoris' => 300,
                'viršelis' => 'auksinis',
                'formatas' => 1.5,
                'kalba' => ['lt'],
                'puslapiai' => 'x12',
                'serija' => null,
                'leidimas' => 2,
                'spalva' => true,
                'dydis' => 'M',
            ],
        ], [
            'allowed_keys' => ['viršelis', 'formatas', 'kalba', 'puslapiai', 'serija', 'leidimas', 'dydis'],
            'rules' => [
                'viršelis' => [
                    'enum' => ['kieti', 'minkšti'],
                ],
                'formatas' => [
                    'enum' => ['1.5'],
                ],
                'kalba' => [
                    'enum' => ['lt'],
                ],
                'puslapiai' => [
                    'pattern' => '\d+',
                ],
                'serija' => [
                    'enum' => ['klasika'],
                ],
                'leidimas' => [
                    'pattern' => '\d+',
                ],
                'dydis' => [
                    'enum' => ['S', 1],
                ],
            ],
        ]);

        self::assertNull($reject);
        self::assertSame([
            ['attribute_unknown_key', 'properties', '0=be rakto'],
            ['attribute_unknown_key', 'properties', 'svoris=300'],
            ['attribute_invalid_value', 'viršelis', 'not in enum: auksinis'],
            ['attribute_invalid_value', 'kalba', 'value is not scalar'],
            ['attribute_invalid_value', 'puslapiai', 'pattern mismatch: x12'],
            ['attribute_unknown_key', 'properties', 'spalva=true'],
        ], $issues);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array{allowed_keys: list<string>, rules: array<string, array<string, mixed>>}|null $schema
     * @return array{array<string, mixed>, string|null, list<array{string, string, string|null}>}
     */
    private function validate(array $fields, ?array $schema = null): array
    {
        $buffer = new IssueBuffer();
        $result = null;
        StderrCapture::during(static function () use ($fields, $schema, $buffer, &$result): void {
            $result = ItemValidator::apply($fields + [
                'title' => 'Pavadinimas',
            ], self::URL, $schema, $buffer);
        });
        self::assertNotNull($result);

        return [
            $result->fields,
            $result->rejection,
            array_map(
                static fn (array $issue): array => [$issue['issue'], $issue['field'], $issue['raw_value']],
                $buffer->drain(),
            ),
        ];
    }
}
