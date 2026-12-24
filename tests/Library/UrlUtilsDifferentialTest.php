<?php

declare(strict_types=1);

namespace Tests\Library;

use App\Support\UrlUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Typed;

final class UrlUtilsDifferentialTest extends TestCase
{
    /**
     * @return iterable<mixed>
     */
    public static function urls(): iterable
    {
        $golden = Typed::json(Typed::file(__DIR__ . '/../golden/urls.json'));

        foreach ($golden as $input => $expected) {
            yield $input => [$input, Typed::string($expected)];
        }
    }

    #[DataProvider('urls')]
    public function testMatchesPython(string $input, string $expected): void
    {
        self::assertSame($expected, UrlUtils::normalize($input));
    }
}
