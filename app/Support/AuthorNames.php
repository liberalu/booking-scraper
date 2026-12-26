<?php

declare(strict_types=1);

namespace App\Support;

final class AuthorNames
{
    private const string SEPARATORS = '/(?:,\s|;|\s&\s|\s\/\s|\s+and\s+|\s+ir\s+)/iu';

    /**
     * @return list<string>
     */
    public static function split(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }
        $split = preg_split(self::SEPARATORS, $raw);
        $parts = array_values(array_filter(
            array_map(trim(...), $split === false ? [] : $split),
            static fn (string $part): bool => $part !== '',
        ));

        return $parts !== [] ? $parts : [trim($raw)];
    }

    /**
     * The form two spellings of one name share.
     */
    public static function normalize(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($name, 'UTF-8')) ?? '');
    }
}
