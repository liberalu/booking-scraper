<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Models\Shop;
use App\Support\Config;
use App\Support\Database;
use App\Support\FlareSolverrSettings;
use App\Support\ShopSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestDatabase;

final class ConfigFilesTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/config-files-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/shops', 0700, true);
        $this->shopFile(<<<'TOML'
            [shop]
            base_url = "https://corner.test"

            [discover.categories]
            url = ["", 7, "https://corner.test/a", "https://corner.test/b"]
            TOML);
    }

    protected function tearDown(): void
    {
        foreach (['/shops/corner.toml', '/default.toml'] as $file) {
            if (is_file($this->dir . $file)) {
                unlink($this->dir . $file);
            }
        }
        rmdir($this->dir . '/shops');
        rmdir($this->dir);
    }

    public function testAShopIsReadFromTheGivenDirectoryWithItsDefaults(): void
    {
        file_put_contents($this->dir . '/default.toml', "[scrapy]\nmax_retries = 9\n");

        $config = Config::forShop('corner', $this->dir);

        self::assertSame('https://corner.test', $config->baseUrl());
        self::assertSame(9, $config->maxRetries());
    }

    public function testWithoutADefaultFileTheBuiltInDefaultsApply(): void
    {
        self::assertSame(2, Config::forShop('corner', $this->dir)->maxRetries());
    }

    public function testUnusableStrategyUrlsAreLeftOut(): void
    {
        self::assertSame(
            ['https://corner.test/a', 'https://corner.test/b'],
            Config::forShop('corner', $this->dir)->strategyUrls('categories'),
        );
    }

    public function testTheShopFileWinsOverTheDefaultsAndTheDatabaseOverBoth(): void
    {
        file_put_contents($this->dir . '/default.toml', "[scrapy]\nconcurrent_requests_per_domain = 2\n");
        self::assertSame(2, Config::forShop('corner', $this->dir)->concurrency());

        $this->shopFile("[scraping]\nconcurrent_requests_per_domain = 3\n");
        $config = Config::forShop('corner', $this->dir);
        self::assertSame(3, $config->concurrency());

        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();

        try {
            $shopId = Shop::firstOrCreate([
                'name' => 'config-files-test',
            ], [
                'base_url' => 'https://corner.test',
            ])->id;
            DB::table('shop_settings')->insert([
                [
                    'shop_id' => $shopId,
                    'key' => 'concurrent_requests_per_domain',
                    'value' => '5',
                    'type' => 'int',
                ],
                [
                    'shop_id' => $shopId,
                    'key' => 'download_delay',
                    'value' => '7.5',
                    'type' => 'float',
                ],
            ]);
            ShopSettings::forgetCache();
            $config->applyShopSettings('config-files-test');
        } finally {
            DB::rollBack();
            ShopSettings::forgetCache();
        }

        self::assertSame(5, $config->concurrency());
        self::assertSame(7.5, $config->downloadDelay());
    }

    public function testAShopWithoutAFileIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains("Shop config not found: {$this->dir}/shops/nowhere.toml");
        Config::forShop('nowhere', $this->dir);
    }

    public function testMatchTrustIsReadFromTheFileAndDefaultsToTheMiddle(): void
    {
        self::assertSame(50, Config::forShop('corner', $this->dir)->matchTrust());

        $this->shopFile("[match]\ntrust = \"70\"\n");

        self::assertSame(70, Config::forShop('corner', $this->dir)->matchTrust());
    }

    public function testShopSettingsAreReadOnceUntilTheCacheIsForgotten(): void
    {
        Database::boot(TestDatabase::dsn());
        DB::beginTransaction();

        try {
            $shopId = DB::table('shops')->insertGetId([
                'name' => 'config-files-test',
                'base_url' => 'https://corner.test',
            ], 'id');
            $delays = DB::table('shop_settings')->where('shop_id', $shopId)->where('key', 'download_delay');
            DB::table('shop_settings')->insert([
                'shop_id' => $shopId,
                'key' => 'download_delay',
                'value' => '7.5',
                'type' => 'float',
            ]);
            ShopSettings::forgetCache();
            self::assertSame(7.5, ShopSettings::downloadDelay('config-files-test', 1.0));

            $delays->update([
                'value' => '9',
            ]);
            self::assertSame(7.5, ShopSettings::downloadDelay('config-files-test', 1.0));

            ShopSettings::forgetCache();
            self::assertSame(9.0, ShopSettings::downloadDelay('config-files-test', 1.0));
        } finally {
            DB::rollBack();
            ShopSettings::forgetCache();
        }
    }

    public function testAWholeNumberMayBeWrittenAsText(): void
    {
        $this->shopFile("[scraping]\nmax_retries = \"4\"\n");

        self::assertSame(4, Config::forShop('corner', $this->dir)->maxRetries());
    }

    #[DataProvider('invalidIntegers')]
    public function testRejectsASettingThatIsNotAnInteger(string $value): void
    {
        $this->shopFile("[scraping]\nmax_retries = {$value}\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains("Setting 'max_retries' must be an integer.");
        Config::forShop('corner', $this->dir)->maxRetries();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIntegers(): iterable
    {
        yield 'words' => ['"often"'];
        yield 'fraction' => ['2.5'];
        yield 'boolean' => ['true'];
    }

    #[DataProvider('delays')]
    public function testReadsADelayInEveryNumericNotation(string $written, float $delay): void
    {
        $this->shopFile("[scraping]\ndownload_delay = {$written}\n");

        self::assertSame($delay, Config::forShop('corner', $this->dir)->downloadDelay());
    }

    /**
     * @return iterable<string, array{string, float}>
     */
    public static function delays(): iterable
    {
        yield 'whole' => ['2', 2.0];
        yield 'fraction' => ['0.25', 0.25];
        yield 'text' => ['"1.5"', 1.5];
    }

    #[DataProvider('invalidDelays')]
    public function testRejectsADelayThatIsNotANumber(string $written): void
    {
        $this->shopFile("[scraping]\ndownload_delay = {$written}\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains("Setting 'download_delay' must be numeric.");
        Config::forShop('corner', $this->dir)->downloadDelay();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidDelays(): iterable
    {
        yield 'words' => ['"slowly"'];
        yield 'boolean' => ['true'];
    }

    #[DataProvider('unusableBaseUrls')]
    public function testRejectsAShopWithoutABaseUrl(string $block): void
    {
        $this->shopFile($block);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('[shop].base_url missing for corner');
        Config::forShop('corner', $this->dir)->baseUrl();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableBaseUrls(): iterable
    {
        yield 'no shop block' => [''];
        yield 'empty' => ["[shop]\nbase_url = \"\"\n"];
        yield 'not text' => ["[shop]\nbase_url = 7\n"];
    }

    /**
     * @param array{int, int, float, bool} $expected
     */
    #[DataProvider('solverBlocks')]
    public function testReadsTheFlareSolverrBlock(string $block, array $expected): void
    {
        $this->shopFile("[flaresolverr]\nendpoint = \"http://file/v1\"\n{$block}");

        $settings = $this->flaresolverr('');

        self::assertNotNull($settings);
        self::assertSame('http://file/v1', $settings->endpoint);
        self::assertSame($expected, [
            $settings->maxTimeoutMs,
            $settings->sessionTtlMinutes,
            $settings->minDelaySeconds,
            $settings->stopsOnRateLimit,
        ]);
    }

    /**
     * @return iterable<string, array{string, array{int, int, float, bool}}>
     */
    public static function solverBlocks(): iterable
    {
        yield 'only the endpoint' => ['', [120000, 25, 0.0, false]];
        yield 'everything' => [
            "max_timeout_ms = 25000\nsession_ttl_minutes = 5\nmin_delay = 1.5\nstop_on_rate_limit = true\n",
            [25000, 5, 1.5, true],
        ];
        yield 'a whole delay' => ["min_delay = 3\n", [120000, 25, 3.0, false]];
    }

    public function testTheEnvironmentMovesTheFlareSolverrEndpoint(): void
    {
        self::assertNull($this->flaresolverr('http://environment/v1'), 'it does not switch FlareSolverr on');

        $this->shopFile("[flaresolverr]\nendpoint = \"http://file/v1\"\n");

        self::assertSame('http://environment/v1', $this->flaresolverr('http://environment/v1')?->endpoint);
        self::assertSame('http://file/v1', $this->flaresolverr(null)?->endpoint);
    }

    public function testAnEmptyUrlPatternIsNoPattern(): void
    {
        self::assertNull(Config::forShop('corner', $this->dir)->urlIncludePattern());

        $this->shopFile("[discover]\nurl_include_pattern = \"\"\n");
        self::assertNull(Config::forShop('corner', $this->dir)->urlIncludePattern());

        $this->shopFile("[discover]\nurl_include_pattern = \"^https\"\n");
        self::assertSame('^https', Config::forShop('corner', $this->dir)->urlIncludePattern());
    }

    private function flaresolverr(?string $environmentEndpoint): ?FlareSolverrSettings
    {
        $before = getenv('FLARESOLVERR_ENDPOINT');
        putenv($environmentEndpoint === null ? 'FLARESOLVERR_ENDPOINT' : "FLARESOLVERR_ENDPOINT={$environmentEndpoint}");

        try {
            return Config::forShop('corner', $this->dir)->flaresolverr();
        } finally {
            putenv($before === false ? 'FLARESOLVERR_ENDPOINT' : "FLARESOLVERR_ENDPOINT={$before}");
        }
    }

    private function shopFile(string $toml): void
    {
        file_put_contents($this->dir . '/shops/corner.toml', $toml);
    }
}
