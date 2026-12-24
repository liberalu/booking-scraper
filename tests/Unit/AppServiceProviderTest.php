<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Contracts\RunLauncher;
use App\Providers\AppServiceProvider;
use App\Repositories\Contracts\CrawlerPersistenceRepositoryInterface;
use App\Repositories\Contracts\RunLifecycleRepositoryInterface;
use App\Repositories\Contracts\SchedulerRepositoryInterface;
use App\Repositories\CrawlerPersistenceRepository;
use App\Repositories\RunLifecycleRepository;
use App\Repositories\SchedulerRepository;
use App\Support\CrawlSpawner;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AppServiceProviderTest extends TestCase
{
    protected function tearDown(): void
    {
        Model::shouldBeStrict();
        parent::tearDown();
    }

    /**
     * @param class-string $contract
     * @param class-string $implementation
     */
    #[DataProvider('contracts')]
    public function testResolvesAContractToItsImplementation(string $contract, string $implementation): void
    {
        self::assertInstanceOf($implementation, $this->app->make($contract));
    }

    /**
     * @return iterable<string, array{class-string, class-string}>
     */
    public static function contracts(): iterable
    {
        yield 'launcher' => [RunLauncher::class, CrawlSpawner::class];
        yield 'crawler persistence' => [CrawlerPersistenceRepositoryInterface::class, CrawlerPersistenceRepository::class];
        yield 'run lifecycle' => [RunLifecycleRepositoryInterface::class, RunLifecycleRepository::class];
        yield 'scheduler' => [SchedulerRepositoryInterface::class, SchedulerRepository::class];
    }

    #[DataProvider('environments')]
    public function testModelsAreStrictOutsideProduction(string $environment, bool $strict): void
    {
        Model::shouldBeStrict(!$strict);
        config([
            'app.env' => $environment,
        ]);

        (new AppServiceProvider($this->app))->boot();

        self::assertSame($strict, Model::preventsLazyLoading());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function environments(): iterable
    {
        yield 'production' => ['production', false];
        yield 'local' => ['local', true];
    }

    #[DataProvider('clients')]
    public function testSpawnsAreLimitedToThirtyAMinutePerClient(?string $ip, string $key): void
    {
        $limiter = RateLimiter::limiter('spawn');
        self::assertNotNull($limiter);
        $limit = $limiter(new Request(server: $ip === null ? [] : [
            'REMOTE_ADDR' => $ip,
        ]));

        self::assertInstanceOf(Limit::class, $limit);
        self::assertSame([30, 60, $key], [$limit->maxAttempts, $limit->decaySeconds, $limit->key]);
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function clients(): iterable
    {
        yield 'known address' => ['203.0.113.7', '203.0.113.7'];
        yield 'no address' => [null, 'unknown'];
    }
}
