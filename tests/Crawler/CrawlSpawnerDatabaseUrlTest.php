<?php

declare(strict_types=1);

namespace Tests\Crawler;

use App\Support\CrawlSpawner;
use App\Support\Database;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\TestDatabase;

final class CrawlSpawnerDatabaseUrlTest extends TestCase
{
    public function testACrawlProcessSpawnsIntoTheDatabaseItIsUsing(): void
    {
        $dsn = TestDatabase::dsn();
        Database::boot($dsn);

        $spawner = new CrawlSpawner();
        $method = new ReflectionMethod($spawner, 'databaseUrl');

        self::assertSame($dsn, $method->invoke($spawner));
    }
}
