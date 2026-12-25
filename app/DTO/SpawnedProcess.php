<?php

declare(strict_types=1);

namespace App\DTO;

/**
 * A crawl started as its own process.
 */
final readonly class SpawnedProcess
{
    /**
     * @param ?int $pid null when the shell did not report one
     * @param list<string> $command
     */
    public function __construct(
        public string $log,
        public ?int $pid,
        public array $command,
    ) {
    }
}
