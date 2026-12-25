<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Crawler\SuspendDetector;
use PHPUnit\Framework\TestCase;

final class SuspendDetectorTest extends TestCase
{
    public function testItReportsASleepOnce(): void
    {
        $asleep = 0.0;
        $detector = new SuspendDetector(static function () use (&$asleep): float {
            return microtime(true) - $asleep;
        });

        self::assertFalse($detector->hasSlept(), 'the first call has nothing to compare with');
        self::assertFalse($detector->hasSlept());

        $asleep = 600.0;
        self::assertTrue($detector->hasSlept());
        self::assertFalse($detector->hasSlept(), 'one sleep is reported once');
    }

    public function testARunningMachineNeverSleeps(): void
    {
        $detector = new SuspendDetector();

        self::assertFalse($detector->hasSlept());
        self::assertFalse($detector->hasSlept());
    }
}
