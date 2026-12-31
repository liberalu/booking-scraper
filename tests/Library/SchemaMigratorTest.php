<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Schema\Migrator;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestDatabase;
use Tests\Support\Typed;

final class SchemaMigratorTest extends TestCase
{
    private string $dbName = '';
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dbName = 'bs_migrator_test_' . bin2hex(random_bytes(6));
        $this->admin()->exec('CREATE DATABASE "' . $this->dbName . '"');

        $this->dir = sys_get_temp_dir() . '/' . $this->dbName;
        mkdir($this->dir);
        file_put_contents(
            $this->dir . '/0001_first.sql',
            "CREATE TABLE public.widgets (id integer PRIMARY KEY);\n",
        );
    }

    protected function tearDown(): void
    {
        $temporaryRoot = rtrim(sys_get_temp_dir(), '/') . '/';
        if (str_starts_with($this->dir, $temporaryRoot . 'bs_migrator_test_')) {
            foreach (Typed::glob($this->dir . '/*') as $file) {
                unlink($file);
            }
            if (is_dir($this->dir)) {
                rmdir($this->dir);
            }
        }
        if ($this->dbName !== '') {
            $this->admin()->exec('DROP DATABASE IF EXISTS "' . $this->dbName . '" WITH (FORCE)');
        }
    }

    public function testApplyCreatesTheObjectsAndRecordsTheVersion(): void
    {
        $migrator = $this->migrator();

        self::assertSame(['0001_first'], $migrator->apply());
        self::assertSame([], $migrator->pending());
        self::assertArrayHasKey('0001_first', $migrator->applied());
        self::assertTrue($this->exists('widgets'));
    }

    public function testApplyingTwiceAppliesNothingTwice(): void
    {
        $this->migrator()->apply();

        self::assertSame([], $this->migrator()->apply());
    }

    public function testASecondMigrationIsPickedUpInOrder(): void
    {
        $this->migrator()->apply();
        file_put_contents(
            $this->dir . '/0002_second.sql',
            "ALTER TABLE public.widgets ADD COLUMN label text;\n",
        );

        self::assertSame(['0002_second'], $this->migrator()->apply());
    }

    public function testEditingAnAppliedMigrationIsReportedAsDrift(): void
    {
        $this->migrator()->apply();
        self::assertSame([], $this->migrator()->drift());

        file_put_contents(
            $this->dir . '/0001_first.sql',
            "CREATE TABLE public.widgets (id integer PRIMARY KEY, label text);\n",
        );

        self::assertSame(['0001_first'], $this->migrator()->drift());
    }

    public function testItRefusesADatabaseAlembicHasStamped(): void
    {
        $this->target()->exec('CREATE TABLE public.alembic_version (version_num varchar(32))');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Alembic owns its schema/');
        $this->migrator()->apply();
    }

    public function testAdoptOverridesTheAlembicGuard(): void
    {
        $this->target()->exec('CREATE TABLE public.alembic_version (version_num varchar(32))');

        self::assertSame(['0001_first'], $this->migrator()->apply(adopt: true));
    }

    public function testAFailedMigrationLeavesNoLedgerRow(): void
    {
        file_put_contents($this->dir . '/0002_broken.sql', "SELECT this_does_not_exist();\n");

        try {
            $this->migrator()->apply();
            self::fail('expected the broken migration to throw');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('0002_broken', $runtimeException->getMessage());
        }

        self::assertSame(['0001_first'], array_keys($this->migrator()->applied()));
    }

    public function testAMisnamedMigrationFileIsRejected(): void
    {
        file_put_contents($this->dir . '/add_stuff.sql', "SELECT 1;\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/NNNN_lower_snake/');
        $this->migrator()->available();
    }

    public function testTheCheckedInMigrationsAreOrdered(): void
    {
        $shipped = array_keys(new Migrator($this->target(), Migrator::defaultDir())->available());

        self::assertSame([
            '0001_baseline',
            '0002_request_retry_event',
            '0003_query_indexes',
            '0004_postgres_observability',
            '0005_book_work_edition_languages',
            '0006_shop_book_condition',
            '0007_book_original_title_binding_unimarc',
            '0008_book_merged_libis_codes',
        ], $shipped);
    }

    private function migrator(): Migrator
    {
        return new Migrator($this->target(), $this->dir);
    }

    private function exists(string $table): bool
    {
        return (bool) Typed::statement($this->target()->query("SELECT to_regclass('public.{$table}') IS NOT NULL"))->fetchColumn();
    }

    private function target(): PDO
    {
        return Migrator::connect($this->clusterDsn($this->dbName));
    }

    private function admin(): PDO
    {
        return Migrator::connect($this->clusterDsn('postgres'));
    }

    private function clusterDsn(string $database): string
    {
        $base = TestDatabase::dsn();

        return preg_replace('#/[^/]*$#', '/' . $database, $base) ?? $base;
    }
}
