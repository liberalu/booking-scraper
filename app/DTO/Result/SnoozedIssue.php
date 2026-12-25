<?php

declare(strict_types=1);

namespace App\DTO\Result;

use Illuminate\Support\Carbon;

final readonly class SnoozedIssue
{
    public function __construct(
        public Carbon $until,
        public int $days,
    ) {
    }

    /**
     * @return array{snoozed_until: string, days: int}
     */
    public function toArray(): array
    {
        return [
            'snoozed_until' => $this->until->format($this->until->micro === 0 ? 'Y-m-d\TH:i:sP' : 'Y-m-d\TH:i:s.uP'),
            'days' => $this->days,
        ];
    }
}
