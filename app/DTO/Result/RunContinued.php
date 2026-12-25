<?php

declare(strict_types=1);

namespace App\DTO\Result;

final readonly class RunContinued
{
    private const string STATUS = 'continued';

    public function __construct(
        public int $runId,
        public string $shop,
    ) {
    }

    /**
     * @return array{status: string, run_id: int, shop: string}
     */
    public function toArray(): array
    {
        return [
            'status' => self::STATUS,
            'run_id' => $this->runId,
            'shop' => $this->shop,
        ];
    }
}
