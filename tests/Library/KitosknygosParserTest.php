<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\Kitosknygos\Parser;
use App\Support\Config;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KitosknygosParserTest extends TestCase
{
    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('productPages')]
    public function testReadsAProductPage(string $page, array $expected): void
    {
        $this->assertFields($expected, Parser::parseProductPage($this->fixture($page))->fields);
    }

    public static function productPages(): Iterator
    {
        yield 'printed book that also names its e-book' => ['product_page.html', [
            'title' => 'Tobula nepažįstamoji',
            'author' => 'Megan Miranda',
            'price' => null,
            'in_stock' => false,
            'isbn' => '9786094273346',
            'publisher' => 'Kitos knygos',
            'image_url' => 'https://www.kitosknygos.lt/var/kitosknygos/storage/images/knygos/tobula-nepazistamoji/71258-3-eng-GB/Tobula-nepazistamoji_large.jpg',
            'categories' => ['Psichologinis trileris'],
            'year' => 2018,
            'pages' => 320,
            'cover_type' => 'Kietais viršeliais',
            'format' => 'hardcover',
            'translator' => 'Gabija Lebednykaitė',
            'rating' => '4.5',
            'review_count' => 10,
            'type' => 'book',
            'is_book_product' => true,
            'book_score' => 7,
        ]];
        yield 'specs that start with the year' => ['photo_page.html', [
            'isbn' => '9786094270673',
            'categories' => [],
            'year' => 2012,
            'format' => 'paperback',
            'translator' => 'Jūratė Juškienė',
        ]];
        yield 'nobody voted' => ['unrated_page.html', [
            'isbn' => '9789955640370',
            'rating' => null,
            'review_count' => 0,
        ]];
    }

    public function testReadsTheListing(): void
    {
        $listing = Parser::parseCategoryPage($this->fixture('category_page.html'))->toArray();

        self::assertNull($listing['total']);
        self::assertSame([
            [
                'url' => 'https://www.kitosknygos.lt/knygos/Nervas-klajoklis.-Mazasis-romanas',
                'title' => 'Nervas klajoklis. Mažasis romanas',
                'price' => null,
                'in_stock' => false,
            ],
            [
                'url' => 'https://www.kitosknygos.lt/knygos/Atsiauriu-zvilgsniu.-Fotografija-feminizmas-ir-motinyste',
                'title' => 'Atšiauriu žvilgsniu. Fotografija, feminizmas ir motinystė',
                'price' => null,
                'in_stock' => false,
            ],
        ], $listing['products']);
    }

    public function testAPageWithoutABookIsNotABook(): void
    {
        $parsed = Parser::parseProductPage('<html><body>404</body></html>')->fields;

        self::assertNull($parsed['title']);
        self::assertNull($parsed['description']);
        self::assertNull($parsed['image_url']);
        self::assertFalse($parsed['is_book_product']);
        self::assertSame('non_book', $parsed['type']);
    }

    public function testReadsACoverInCapitalsAndTrimsTheDescription(): void
    {
        $parsed = Parser::parseProductPage(
            '<div class="knyga"><p class="duomenys">romanas / KIETI VIRŠELIAI</p><div class="anotacija"> <p>Apie</p> </div></div>',
        )->fields;

        self::assertSame('KIETI VIRŠELIAI', $parsed['cover_type']);
        self::assertSame('<p>Apie</p>', $parsed['description']);
    }

    #[DataProvider('urls')]
    public function testCollectsPublishedBooksOnly(string $path, bool $collected): void
    {
        $pattern = Config::forShop('kitosknygos')->urlIncludePattern();

        self::assertSame($collected, preg_match('~' . $pattern . '~', 'https://www.kitosknygos.lt' . $path) === 1);
    }

    public static function urls(): Iterator
    {
        yield 'book' => ['/knygos/Kiberiada', true];
        yield 'photography book' => ['/Fotografijos-knygos/Fotografo-mintis', true];
        yield 'upcoming book' => ['/knygos/Numatoma-isleisti/Rytine-zvaigzde', false];
        yield 'souvenir' => ['/Suvenyrai-ir-knygu-rinkiniai/Maiselis-Kates-lopsys', false];
    }

    public function testThereIsNoSitemapDiscovery(): void
    {
        self::assertSame([], Parser::parseSitemapUrls('<urlset></urlset>'));
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    private function assertFields(array $expected, array $actual): void
    {
        foreach ($expected as $field => $value) {
            self::assertArrayHasKey($field, $actual);
            self::assertSame($value, $actual[$field], $field);
        }
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/../fixtures/kitosknygos/' . $name);
    }
}
