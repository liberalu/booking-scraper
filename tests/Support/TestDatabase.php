<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Schema\Migrator;
use PDO;

final class TestDatabase
{
    private const string DEFAULT_DSN = 'postgresql://postgres:postgres@localhost:5433/book_scraper_php_test';

    private static ?string $dsn = null;

    public static function dsn(): string
    {
        return self::$dsn ??= self::resolve();
    }

    /**
     * Infection runs mutants in parallel and numbers its processes through TEST_TOKEN.
     */
    public static function processSuffix(): string
    {
        $token = getenv('TEST_TOKEN');

        return is_string($token) && ctype_digit($token) ? '_' . $token : '';
    }

    private static function resolve(): string
    {
        $configured = getenv('TEST_DATABASE_URL');
        $shared = is_string($configured) && $configured !== '' ? $configured : self::DEFAULT_DSN;
        $suffix = self::processSuffix();
        if ($suffix === '') {
            return $shared;
        }

        $own = $shared . $suffix;
        $name = substr($own, (int) strrpos($own, '/') + 1);
        $admin = Migrator::connect($shared);
        $exists = $admin->prepare('select 1 from pg_database where datname = ?');
        $exists->execute([$name]);
        if ($exists->fetch(PDO::FETCH_NUM) === false) {
            $admin->exec('create database "' . $name . '"');
        }

        (new Migrator(Migrator::connect($own), Migrator::defaultDir()))->apply();

        return $own;
    }
}
