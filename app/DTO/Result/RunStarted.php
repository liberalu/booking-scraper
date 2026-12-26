<?php

declare(strict_types=1);

namespace App\DTO\Result;

use App\Enums\ScanMode;

final readonly class RunStarted
{
    private const string STATUS = 'started';

    public function __construct(
        public string $shop,
        public string $phase,
        public string $strategy,
        public ScanMode $mode,
    ) {
    }

    /**
     * @return array{status: string, shop: string, phase: string, strategy: string, mode: string}
     */
    public function toArray(): array
    {
        return [
            'status' => self::STATUS,
            'shop' => $this->shop,
            'phase' => $this->phase,
            'strategy' => $this->strategy,
            'mode' => $this->mode->value,
        ];
    }
}
