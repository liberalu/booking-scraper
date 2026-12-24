<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Crawler\RestartArguments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RestartArgumentsTest extends TestCase
{
    /**
     * @param  array<string, string>  $options
     * @param  list<string>  $expected
     */
    #[DataProvider('commands')]
    public function test_a_restart_repeats_the_command_it_replaces(string $phase, array $options, array $expected): void
    {
        self::assertSame($expected, RestartArguments::for($phase, $options, 'pegasas', 42));
    }

    /** @return iterable<string, array{string, array<string, string>, list<string>}> */
    public static function commands(): iterable
    {
        yield 'discover keeps its strategy, cap and cron job' => [
            'discover',
            ['shop' => 'pegasas', 'strategy' => 'lupasearch', 'max-pages' => '3', 'cron-job-id' => '7', 'resumed-attempt' => '1'],
            ['discover', '--shop=pegasas', '--strategy=lupasearch', '--max-pages=3', '--cron-job-id=7'],
        ];
        yield 'scan adopts its own run instead of rebuilding the queue' => [
            'scan',
            ['shop' => 'pegasas', 'mode' => 'full', 'max-urls' => '0', 'cron-job-id' => '7', 'urls-file' => '/gone'],
            ['scan', '--shop=pegasas', '--cron-job-id=7', '--adopt-run-id=42'],
        ];
        yield 'the database password never reaches the argument list' => [
            'discover',
            ['strategy' => 'graphql', 'database' => 'postgresql://u:secret@h/db'],
            ['discover', '--shop=pegasas', '--strategy=graphql'],
        ];
    }
}
