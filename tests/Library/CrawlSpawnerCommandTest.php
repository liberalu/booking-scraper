<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Enums\RunPhase;
use App\Runs\RunLaunchRequest;
use App\Support\CrawlSpawner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CrawlSpawnerCommandTest extends TestCase
{
    /**
     * @param list<string> $options
     */
    #[DataProvider('discoverRequests')]
    public function testADiscoverCarriesOnlyTheOptionsItWasGiven(RunLaunchRequest $request, array $options): void
    {
        $root = dirname(__DIR__, 2);

        self::assertSame(
            ['php', "{$root}/artisan", 'crawler:run', 'discover', '--shop=vaga', ...$options],
            CrawlSpawner::buildCommand($request, 'php', "{$root}/bin"),
        );
    }

    /**
     * @return iterable<string, array{RunLaunchRequest, list<string>}>
     */
    public static function discoverRequests(): iterable
    {
        yield 'nothing but the shop' => [new RunLaunchRequest(RunPhase::Discover, 'vaga'), []];
        yield 'a capped restart' => [
            new RunLaunchRequest(
                RunPhase::Discover,
                'vaga',
                strategy: 'categories',
                maxPages: 3,
                maxBands: 4,
                resumedAttempt: 2,
            ),
            ['--strategy=categories', '--max-pages=3', '--max-bands=4', '--resumed-attempt=2'],
        ];
    }

    #[DataProvider('directoriesWithoutArtisan')]
    public function testNamesTheMissingEntryPoint(string $binDirectory, string $artisan): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains("Run entry point not found at {$artisan}");
        CrawlSpawner::buildCommand(new RunLaunchRequest(RunPhase::Validate, 'vaga'), 'php', $binDirectory);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function directoriesWithoutArtisan(): iterable
    {
        yield 'trailing slash' => ['/no-such-project/bin/', '/no-such-project/artisan'];
        yield 'the filesystem root' => ['/', '/artisan'];
    }
}
