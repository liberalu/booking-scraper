<?php

declare(strict_types=1);

namespace App\DTO;

final readonly class ValidatedItem
{
    /**
     * @param array<string, mixed> $fields the parsed page, cleaned up
     * @param ?string $rejection why the page must not be saved
     */
    public function __construct(
        public array $fields,
        public ?string $rejection = null,
    ) {
    }
}
