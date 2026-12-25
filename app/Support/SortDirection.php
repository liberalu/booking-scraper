<?php

declare(strict_types=1);

namespace App\Support;

enum SortDirection: string
{
    case Asc = 'asc';
    case Desc = 'desc';

    /**
     * Newest or largest first unless the caller asked for the opposite.
     */
    public static function fromInput(?string $value): self
    {
        return self::tryFrom($value ?? '') ?? self::Desc;
    }
}
