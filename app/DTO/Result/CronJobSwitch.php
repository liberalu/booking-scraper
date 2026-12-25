<?php

declare(strict_types=1);

namespace App\DTO\Result;

final readonly class CronJobSwitch
{
    public function __construct(
        public int $id,
        public bool $isEnabled,
    ) {
    }

    /**
     * @return array{id: int, enabled: bool}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'enabled' => $this->isEnabled,
        ];
    }
}
