<?php

declare(strict_types=1);

namespace App\Queries\Api;

use App\DTO\ReadModel\PriceChange;
use App\DTO\Request\PriceQueryInput;
use App\Repositories\PriceReadRepository;

final readonly class PricesQuery
{
    public function __construct(
        private PriceReadRepository $prices,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(PriceQueryInput $input): array
    {
        $changes = $this->prices->changes($input);

        return [
            'changes' => array_map(static fn (PriceChange $change): array => $change->toArray(), $changes->items),
            ...$changes->meta(),
            'days' => $input->days,
        ];
    }
}
