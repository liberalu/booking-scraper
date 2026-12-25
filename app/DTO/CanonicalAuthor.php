<?php

declare(strict_types=1);

namespace App\DTO;

use App\Repositories\DatabaseRow;

/**
 * One person credited on a library record.
 */
final readonly class CanonicalAuthor
{
    private const string DEFAULT_ROLE = 'author';

    private function __construct(
        public string $name,
        public string $normalizedName,
        public ?string $libisCode,
        public string $role,
        public int $position,
    ) {
    }

    /**
     * @param  array<mixed>  $entry
     * @return ?self null when the entry has no name
     */
    public static function from(array $entry): ?self
    {
        $name = self::text($entry['name'] ?? null);
        if ($name === null) {
            return null;
        }

        return new self(
            name: $name,
            normalizedName: trim(str_replace(',', '', mb_strtolower($name))),
            libisCode: self::text($entry['libis_code'] ?? null),
            role: self::text($entry['role'] ?? null) ?? self::DEFAULT_ROLE,
            position: DatabaseRow::from([
                'position' => $entry['position'] ?? 0,
            ])->int('position'),
        );
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
