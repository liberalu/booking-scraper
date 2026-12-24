<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\DB;
use Tests\Support\TestDatabase;

trait UsesTestDatabase
{
    protected function useTestDatabase(?string $dsn = null): void
    {
        $dsn ??= TestDatabase::dsn();
        $parts = parse_url($dsn);
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.driver' => 'pgsql',
            'database.connections.pgsql.host' => $parts['host'] ?? '127.0.0.1',
            'database.connections.pgsql.port' => $parts['port'] ?? 5433,
            'database.connections.pgsql.database' => ltrim($parts['path'] ?? '', '/'),
            'database.connections.pgsql.username' => $parts['user'] ?? 'postgres',
            'database.connections.pgsql.password' => $parts['pass'] ?? 'postgres',
            'database.connections.pgsql.search_path' => 'public',
        ]);
        DB::purge('pgsql');
    }
}
