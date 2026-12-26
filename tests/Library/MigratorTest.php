<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Schema\Migrator;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestDatabase;

final class MigratorTest extends TestCase
{
    private string $database = '';
    private string $dir = '';
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->database = 'bs_migrator_ledger_test_' . getmypid();
        $admin = $this->connect('postgres');
        $admin->exec('DROP DATABASE IF EXISTS "' . $this->database . '" WITH (FORCE)');
        $admin->exec('CREATE DATABASE "' . $this->database . '"');

        $this->pdo = $this->connect($this->database);

        $this->dir = sys_get_temp_dir() . '/' . $this->database . '_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        // Empty when setUp() could not connect, and then the glob would be '/*'.
        if ($this->dir !== '') {
            foreach ((array) glob($this->dir . '/*') as $file) {
                unlink((string) $file);
            }
            rmdir($this->dir);
        }
        $this->connect('postgres')->exec('DROP DATABASE IF EXISTS "' . $this->database . '" WITH (FORCE)');
    }

    public function testMigrationsAreListedInVersionOrderWhateverOrderTheyWereCreatedIn(): void
    {
        $versions = [
            '0007_g', '0002_b', '0011_k', '0005_e', '0001_a_z', '0009_i',
            '0003_c', '0012_l', '0001_a', '0008_h', '0004_d', '0010_j', '0006_f',
        ];
        foreach ($versions as $version) {
            $this->migration($version, 'SELECT 1;');
        }

        self::assertSame([
            '0001_a', '0001_a_z', '0002_b', '0003_c', '0004_d', '0005_e', '0006_f',
            '0007_g', '0008_h', '0009_i', '0010_j', '0011_k', '0012_l',
        ], array_keys($this->migrator()->available()));
    }

    #[DataProvider('misnamedFiles')]
    public function testRejectsAMisnamedMigration(string $name): void
    {
        $this->migration($name, 'SELECT 1;');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains("Migration filename must be NNNN_lower_snake.sql, got: {$name}.sql");
        $this->migrator()->available();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function misnamedFiles(): iterable
    {
        yield 'something before the number' => ['v0001_first'];
        yield 'five digits' => ['00001_first'];
        yield 'hyphenated suffix' => ['0001_first-draft'];
        yield 'trailing capitals' => ['0001_firstDraft'];
    }

    public function testAppliesEveryPendingMigrationAndReportsEachOne(): void
    {
        $this->migration('0001_first', 'CREATE TABLE public.first ();');
        $this->migration('0002_second', 'CREATE TABLE public.second ();');

        self::assertSame(['0001_first', '0002_second'], $this->migrator()->apply());
        self::assertTrue($this->exists('first'));
        self::assertTrue($this->exists('second'));
    }

    public function testEveryEditedMigrationIsReportedAsDrift(): void
    {
        foreach (['0001_first', '0002_second', '0003_third'] as $version) {
            $this->migration($version, 'SELECT 1;');
        }
        $this->migrator()->apply();
        $this->migration('0001_first', 'SELECT 2;');
        $this->migration('0003_third', 'SELECT 2;');

        self::assertSame(['0001_first', '0003_third'], $this->migrator()->drift());
    }

    public function testTheLedgerIsReadInVersionOrder(): void
    {
        $migrator = $this->migrator();
        $migrator->ensureLedger();

        $this->pdo->exec(
            'INSERT INTO ' . Migrator::LEDGER . " (version, checksum) VALUES ('0002_b', 'x'), ('0003_c', 'x'), ('0001_a', 'x')",
        );

        self::assertSame(['0001_a', '0002_b', '0003_c'], array_keys($migrator->applied()));
    }

    #[DataProvider('invalidLedgerRows')]
    public function testRejectsALedgerRowItCannotTrust(string $values): void
    {
        $this->pdo->exec(
            'CREATE TABLE ' . Migrator::LEDGER . ' (version text, checksum text, applied_at timestamptz)',
        );
        $this->pdo->exec('INSERT INTO ' . Migrator::LEDGER . " VALUES ({$values})");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('The migration ledger contains an invalid row.');
        $this->migrator()->applied();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLedgerRows(): iterable
    {
        yield 'no version' => ["NULL, 'sha256:x', now()"];
        yield 'no checksum' => ["'0001_first', NULL, now()"];
        yield 'no application time' => ["'0001_first', 'sha256:x', NULL"];
    }

    public function testTheAlembicRefusalSaysHowToOverrideIt(): void
    {
        $this->pdo->exec('CREATE TABLE public.alembic_version (version_num varchar(32))');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains(
            'Refusing to migrate: this database has an alembic_version table and no PHP ledger, so Alembic '
            . 'owns its schema. Transferring ownership of an existing catalogue is a separate, deliberate '
            . 'step — pass --adopt to do it anyway.',
        );
        $this->migrator()->apply();
    }

    /**
     * @param list<string> $executed
     */
    #[DataProvider('adoptions')]
    public function testOnlyAnAdoptedAlembicCatalogueSkipsTheBaseline(
        bool $adopt,
        bool $alembic,
        bool $ledger,
        bool $catalogue,
        array $executed,
    ): void {
        $this->migration('0001_baseline', 'CREATE TABLE public.from_baseline ();');
        $this->migration('0002_later', 'CREATE TABLE public.from_later ();');
        if ($alembic) {
            $this->pdo->exec('CREATE TABLE public.alembic_version (version_num varchar(32))');
        }
        if ($ledger) {
            $this->migrator()->ensureLedger();
        }
        if ($catalogue) {
            $this->pdo->exec('CREATE TABLE public.scrape_runs ()');
        }

        self::assertSame($executed, $this->migrator()->apply($adopt));
        self::assertSame(in_array('0001_baseline', $executed, true), $this->exists('from_baseline'));
        self::assertTrue($this->exists('from_later'));
        self::assertSame(['0001_baseline', '0002_later'], array_keys($this->migrator()->applied()));
        self::assertSame([], $this->migrator()->drift());
    }

    /**
     * @return iterable<string, array{bool, bool, bool, bool, list<string>}>
     */
    public static function adoptions(): iterable
    {
        $all = ['0001_baseline', '0002_later'];

        yield 'adopting an Alembic catalogue' => [true, true, false, true, ['0002_later']];
        yield 'adopting an Alembic database without the catalogue' => [true, true, false, false, $all];
        yield 'adopting where a ledger already exists' => [true, true, true, true, $all];
        yield 'adopting a database Alembic never owned' => [true, false, false, true, $all];
        yield 'no adoption, ledger beside Alembic' => [false, true, true, true, $all];
        yield 'no adoption, no Alembic' => [false, false, false, true, $all];
    }

    public function testAdoptingToleratesAnotherProcessRecordingTheBaselineFirst(): void
    {
        $this->migration('0001_baseline', 'CREATE TABLE public.from_baseline ();');
        $this->pdo->exec('CREATE TABLE public.alembic_version (version_num varchar(32))');
        $this->pdo->exec('CREATE TABLE public.scrape_runs ()');
        $this->pdo->exec('CREATE FUNCTION public.record_baseline() RETURNS event_trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO ' . Migrator::LEDGER . " (version, checksum) VALUES ('0001_baseline', 'theirs');
            END \$\$");
        $this->pdo->exec("CREATE EVENT TRIGGER ledger_created ON ddl_command_end WHEN TAG IN ('CREATE TABLE')
            EXECUTE FUNCTION public.record_baseline()");

        self::assertSame([], $this->migrator()->apply(adopt: true));
        self::assertSame('theirs', $this->migrator()->applied()['0001_baseline']['checksum'] ?? null);
        self::assertFalse($this->exists('from_baseline'));
    }

    public function testAdoptingWithoutABaselineFileRunsEverything(): void
    {
        $this->migration('0002_later', 'CREATE TABLE public.from_later ();');
        $this->pdo->exec('CREATE TABLE public.alembic_version (version_num varchar(32))');
        $this->pdo->exec('CREATE TABLE public.scrape_runs ()');

        self::assertSame(['0002_later'], $this->migrator()->apply(adopt: true));
        self::assertSame(['0002_later'], array_keys($this->migrator()->applied()));
    }

    public function testAFailedMigrationIsUndoneAndCanBeRetriedOnTheSameConnection(): void
    {
        $this->migration('0001_broken', 'CREATE TABLE public.half_done (); SELECT 1/0;');
        $migrator = $this->migrator();

        try {
            $migrator->apply();
            self::fail('expected the broken migration to throw');
        } catch (RuntimeException $runtimeException) {
            $cause = $runtimeException->getPrevious();
            self::assertInstanceOf(PDOException::class, $cause);
            self::assertStringContainsString('division by zero', $cause->getMessage());
            self::assertSame(
                'Migration 0001_broken failed: ' . $cause->getMessage(),
                $runtimeException->getMessage(),
            );
        }

        self::assertFalse($this->exists('half_done'));

        $this->migration('0001_broken', 'CREATE TABLE public.half_done ();');
        self::assertSame(['0001_broken'], $migrator->apply());
        self::assertTrue($this->exists('half_done'));
    }

    public function testChecksumNamesItsAlgorithm(): void
    {
        $this->migration('0001_first', 'abc');

        self::assertSame(
            'sha256:ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad',
            Migrator::checksum($this->dir . '/0001_first.sql'),
        );
    }

    private function migration(string $version, string $sql): void
    {
        file_put_contents("{$this->dir}/{$version}.sql", $sql);
    }

    private function migrator(): Migrator
    {
        return new Migrator($this->pdo, $this->dir);
    }

    private function exists(string $table): bool
    {
        $statement = $this->pdo->prepare("SELECT 1 FROM pg_tables WHERE schemaname = 'public' AND tablename = ?");
        $statement->execute([$table]);

        return $statement->fetchColumn() !== false;
    }

    private function connect(string $database): PDO
    {
        $base = TestDatabase::dsn();

        return Migrator::connect(substr($base, 0, (int) strrpos($base, '/')) . '/' . $database);
    }
}
