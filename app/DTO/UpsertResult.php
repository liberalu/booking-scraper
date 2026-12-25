<?php

declare(strict_types=1);

namespace App\DTO;

use App\Models\ShopBook;

final readonly class UpsertResult
{
    /**
     * @param list<FieldChange> $changes
     */
    public function __construct(
        public ShopBook $shopBook,
        public bool $created,
        public ?string $oldPrice,
        public array $changes,
    ) {
    }
}
