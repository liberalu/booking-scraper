<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Repositories\ValidationRepository;
use App\Services\ValidateService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ValidateServiceStructuralTest extends TestCase
{
    public function testTheActiveGateIsWrittenInExactlyOnePlace(): void
    {

        self::assertSame(
            1,
            substr_count($this->source(), 'is_active = true'),
            'is_active = true must only appear inside liveBooks(); '
            . 'a check writing its own gate is the drift that caused seven regressions',
        );
    }

    public function testTheInStockGateIsWrittenInExactlyOnePlace(): void
    {
        self::assertSame(
            1,
            substr_count($this->source(), 'in_stock = true'),
            'in_stock = true must only appear inside liveBooks()',
        );
    }

    public function testEveryCheckGroupIsCalledByRun(): void
    {
        $repositorySource = $this->source();
        $serviceSource = (string) file_get_contents(
            (string) (new ReflectionClass(ValidateService::class))->getFileName(),
        );
        preg_match_all('/public function (check\w+)\(/', $repositorySource, $declared);
        preg_match('/public function run\(.*?\n    }/s', $serviceSource, $runBody);

        self::assertNotEmpty($runBody, 'could not locate run()');
        foreach ($declared[1] as $method) {
            self::assertStringContainsString(
                "\$this->validation->{$method}(",
                $runBody[0],
                "run() never calls {$method}() — its findings would silently never fire",
            );
        }
    }

    private function source(): string
    {
        return (string) file_get_contents(
            (string) (new ReflectionClass(ValidationRepository::class))->getFileName(),
        );
    }
}
