<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class RunItemCounts
{
    public function __construct(
        public int $added,
        public int $updated,
    ) {
    }
}
