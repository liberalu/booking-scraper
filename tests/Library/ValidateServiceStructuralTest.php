<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Repositories\ValidationRepository;
use App\Services\ValidateService;
use App\Services\ValidationChecks;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ValidateServiceStructuralTest extends TestCase
{
    public function testTheActiveGateIsWrittenInExactlyOnePlace(): void
    {
        self::assertSame(
            1,
            substr_count($this->source(ValidationRepository::class), 'is_active", true)'),
            'the is_active gate must only appear inside liveBooks(); '
            . 'a query writing its own gate is the drift that caused seven regressions',
        );
    }

    public function testTheInStockGateIsWrittenInExactlyOnePlace(): void
    {
        self::assertSame(
            1,
            substr_count($this->source(ValidationRepository::class), "'in_stock', true)"),
            'the in_stock gate must only appear inside booksInStock()',
        );
    }

    public function testEveryReadStartsFromAGate(): void
    {
        $repository = $this->source(ValidationRepository::class);

        self::assertSame(1, substr_count($repository, 'ShopBook::'), 'only liveBooks() may start a query on shop_books');
        self::assertStringNotContainsString('->table(', $repository);
    }

    public function testEveryQueryIsUsed(): void
    {
        $callers = $this->source(ValidateService::class) . $this->source(ValidationChecks::class);
        preg_match_all('/public function (?!__construct)(\w+)\(/', $this->source(ValidationRepository::class), $declared);

        self::assertNotEmpty($declared[1]);
        foreach ($declared[1] as $method) {
            self::assertStringContainsString("->{$method}(", $callers, "{$method}() is never called — what it finds would silently never fire");
        }
    }

    public function testEveryCheckIsPartOfTheRun(): void
    {
        $checks = $this->source(ValidationChecks::class);
        preg_match_all('/public function (\w+)\(int \$shopId\): Generator/', $checks, $declared);
        preg_match('/public function all\(.*?\n    }/s', $checks, $all);

        self::assertNotEmpty($declared[1]);
        self::assertNotEmpty($all, 'could not locate all()');
        foreach ($declared[1] as $method) {
            self::assertStringContainsString("...\$this->{$method}(", $all[0], "all() never calls {$method}()");
        }
    }

    /**
     * @param class-string $class
     */
    private function source(string $class): string
    {
        return (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());
    }
}
