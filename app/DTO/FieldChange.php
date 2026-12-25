<?php

declare(strict_types=1);

namespace App\DTO;

/**
 * One field of a listing that a scrape changed, with both values as shop_book_changes stores them.
 */
final readonly class FieldChange
{
    private function __construct(
        public string $field,
        public ?string $old,
        public ?string $new,
    ) {
    }

    public static function between(string $field, mixed $old, mixed $new): self
    {
        return new self($field, self::text($old), self::text($new));
    }

    private static function text(mixed $value): ?string
    {
        return $value === null || is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
    }
}
