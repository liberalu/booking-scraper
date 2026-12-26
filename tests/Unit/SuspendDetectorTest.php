<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\SuspendDetector;
use PHPUnit\Framework\TestCase;

final class SuspendDetectorTest extends TestCase
{
    public function testItReportsASleepOnce(): void
    {
        $asleep = 0;
        $detector = new SuspendDetector(static function () use (&$asleep): int {
            return hrtime(true) - $asleep;
        });

        self::assertFalse($detector->hasSlept(), 'the first call has nothing to compare with');
        self::assertFalse($detector->hasSlept());

        $asleep = 500_000_000;
        self::assertFalse($detector->hasSlept(), 'half a second is the clock being adjusted');

        $asleep = 2_000_000_000;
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
