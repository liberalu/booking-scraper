<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class RunKpis
{
    public function __construct(
        public int $runningNow,
        public int $todayTotal,
        public int $todayOk,
        public int $todayFailed,
        public int $allTime,
    ) {
    }

    /**
     * @return array{running_now: int, today_total: int, today_ok: int, today_failed: int, all_time: int}
     */
    public function toArray(): array
    {
        return [
            'running_now' => $this->runningNow,
            'today_total' => $this->todayTotal,
            'today_ok' => $this->todayOk,
            'today_failed' => $this->todayFailed,
            'all_time' => $this->allTime,
        ];
    }
}
