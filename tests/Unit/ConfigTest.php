<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Crawler\FlareSolverrSettings;
use App\Support\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testCategoryStrategyAcceptsOneOrManyUrlTemplates(): void
    {
        self::assertCount(1, Config::forShop('vaga')->strategyUrls('categories'));
        self::assertCount(2, Config::forShop('humanitas')->strategyUrls('categories'));
        self::assertCount(3, Config::forShop('patogupirkti')->strategyUrls('categories'));
    }

    public function testAlmalitteraGoesThroughFlareSolverrOnlyWhenSwitchedOn(): void
    {
        self::assertNull($this->almalitteraWithSwitch('0'));
        self::assertTrue($this->almalitteraWithSwitch('1')?->stopsOnRateLimit);
    }

    private function almalitteraWithSwitch(string $value): ?FlareSolverrSettings
    {
        $before = getenv('ALMALITTERA_FLARESOLVERR');
        putenv("ALMALITTERA_FLARESOLVERR={$value}");

        try {
            return Config::forShop('almalittera')->flaresolverr();
        } finally {
            putenv($before === false ? 'ALMALITTERA_FLARESOLVERR' : "ALMALITTERA_FLARESOLVERR={$before}");
        }
    }
}
