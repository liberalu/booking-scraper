<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ValidationRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidationRulesAliasTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function aliases(): iterable
    {
        // Magento keeps the numeric product id when a URL key is renamed.
        yield 'pegasas renamed url key, same product id' => ['https://www.pegasas.lt/snaiperis-gyvenimas-yra-kova-22040177', 'https://www.pegasas.lt/snaiperis-gyvenimas-yra-mirtis-22040177/', false];
        // PrestaShop appends a numeric disambiguator to a colliding slug.
        yield 'patogupirkti numeric disambiguator' => ['https://www.patogupirkti.lt/knyga/prime-time-4.html', 'https://www.patogupirkti.lt/knyga/prime-time-4-63594.html', false];
        yield 'really different products' => ['https://www.patogupirkti.lt/knyga/kvepalu-pasaulis.html', 'https://www.patogupirkti.lt/knyga/flirto-pradziamokslis.html', true];
        yield 'product number with leading zeros' => ['https://almalittera.lt/products/000000000011002013', 'https://almalittera.lt/products/11002013', false];
        yield 'leading zeros on the other URL' => ['https://almalittera.lt/products/11002013', 'https://almalittera.lt/products/000000000011002013', false];
        yield 'numeric title with a disambiguator' => ['https://www.patogupirkti.lt/knyga/1984.html', 'https://www.patogupirkti.lt/knyga/1984-63594.html', false];
        yield 'different product numbers' => ['https://almalittera.lt/products/000000000011002013', 'https://almalittera.lt/products/11002014', true];
        yield 'different ids are different products' => ['https://www.pegasas.lt/bebaimis-22763252', 'https://www.pegasas.lt/bebaimis-2701787', true];
    }

    #[DataProvider('aliases')]
    public function testPlatformUrlRewritesAreNotGenuineAliases(string $canon, string $alias, bool $genuine): void
    {
        self::assertSame($genuine, ValidationRules::isGenuineUrlAlias($canon, $alias));
    }

    public function testAUrlWithoutASlugHasNoSlugToMismatch(): void
    {
        $slug = ValidationRules::slugFromUrl('https://vaga.lt/index.php?route=product%2Fproduct&product_id=179298');

        self::assertFalse(ValidationRules::shouldFlagSlugTitle($slug, 'Senieji lietuvių šeimos papročiai'));
    }
}
