<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Parsers\ParserRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Typed;

final class ParserRegistryTest extends TestCase
{
    /**
     * @return array<mixed>
     */
    public static function shops(): array
    {
        return array_map(
            static fn (string $shop): array => [$shop],
            [
                'vaga', 'pegasas', 'patogupirkti', 'humanitas', 'almalittera', 'baltoslankos', 'tytoalba',
                'mintis', 'jotema', 'obuolys', 'kitosknygos', 'ibiblioteka',
            ],
        );
    }

    #[DataProvider('shops')]
    public function testEveryShopResolves(string $shop): void
    {
        self::assertTrue(ParserRegistry::has($shop));
        self::assertTrue(class_exists(ParserRegistry::for($shop)));
    }

    #[DataProvider('shops')]
    public function testEveryParserExposesTheCoreContract(string $shop): void
    {

        foreach (['parseSitemapUrls', 'parseCategoryPage', 'parseProductPage'] as $method) {
            self::assertTrue(
                ParserRegistry::supports($shop, $method),
                "{$shop} is missing {$method}()",
            );
        }
    }

    public function testTheRegistryMatchesTheConfiguredShops(): void
    {

        $configured = array_map(
            static fn (string $path): string => basename($path, '.toml'),
            Typed::glob(__DIR__ . '/../../config/shops/*.toml'),
        );
        sort($configured);

        $registered = ParserRegistry::shops();
        sort($registered);

        self::assertSame($configured, $registered);
    }

    public function testAnUnknownShopNamesWhatDoesExist(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/known shops:.*vaga/');

        ParserRegistry::for('not-a-shop');
    }

    public function testPegasasExposesItsScanUrlRewrite(): void
    {

        self::assertTrue(ParserRegistry::supports('pegasas', 'rewriteScanUrl'));
        self::assertFalse(ParserRegistry::supports('vaga', 'rewriteScanUrl'));
    }
}
