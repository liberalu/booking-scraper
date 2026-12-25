<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class RunList
{
    /**
     * @param Page<RunSummary> $runs
     */
    public function __construct(
        public Page $runs,
        public RunKpis $kpis,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'runs' => array_map(static fn (RunSummary $run): array => $run->toArray(), $this->runs->items),
            ...$this->runs->meta(),
            'kpis' => $this->kpis->toArray(),
        ];
    }
}
