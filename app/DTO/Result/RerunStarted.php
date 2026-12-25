<?php

declare(strict_types=1);

namespace App\DTO\Result;

final readonly class RerunStarted
{
    private const string STATUS = 'started';

    public function __construct(
        public int $rerunOf,
        public string $shop,
    ) {
    }

    /**
     * @return array{status: string, rerun_of: int, shop: string}
     */
    public function toArray(): array
    {
        return [
            'status' => self::STATUS,
            'rerun_of' => $this->rerunOf,
            'shop' => $this->shop,
        ];
    }
}
