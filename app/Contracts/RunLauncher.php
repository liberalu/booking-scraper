<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTO\SpawnedProcess;
use App\Enums\ScanMode;
use App\Runs\RunLaunchRequest;

interface RunLauncher
{
    public function spawn(
        string $phase,
        string $shop,
        string $strategy = '',
        ScanMode $mode = ScanMode::Delta,
        string $urls = '',
        ?int $cronJobId = null,
        string $role = 'operator',
        ?int $adoptRunId = null,
    ): SpawnedProcess;

    public function spawnRequest(RunLaunchRequest $request): SpawnedProcess;
}
