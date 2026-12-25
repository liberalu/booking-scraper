<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

/**
 * How many shop books have a value in one field.
 */
final readonly class FieldCompleteness
{
    public function __construct(
        public string $field,
        public int $present,
        public int $total,
    ) {
    }

    public function missing(): int
    {
        return $this->total - $this->present;
    }

    public function percent(): float
    {
        return $this->total === 0 ? 0.0 : round($this->present / $this->total * 100, 1);
    }
}
