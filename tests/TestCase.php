<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\PendingCommand;

abstract class TestCase extends BaseTestCase
{
    protected function pendingCommand(string $command): PendingCommand
    {
        $pending = $this->artisan($command);
        self::assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }
}
