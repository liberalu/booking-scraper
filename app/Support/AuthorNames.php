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
     * The people a shop's author field names, without the original spelling in brackets. Leaves out
     * what is no author: a lone word ("Paperblanks", "kt."), a code, a company, and a compiler or an editor.
     *
     * @return list<string>
     */
    public static function people(string $raw): array
    {
        $parts = explode("\n", str_replace([',', ';'], "\n", $raw));
        $isList = array_all($parts, static fn (string $part): bool => str_contains(trim($part), ' '));

        $people = [];
        foreach ($isList ? $parts : [str_replace(',', ' ', $raw)] as $part) {
            $name = preg_replace(['/\(\p{Lu}[^)]*\)/u', '/\.(?=\p{L})/u', '/\s+/u'], [' ', '. ', ' '], $part) ?? '';
            $name = trim($name);
            if (preg_match('/^(?!(?:sud|vyr|dail)\.|.*\b(?:knyg|leidykl|kolektyv|sudaryt|uab|limited))[\p{L}\p{M}.\'’–-]+(?: [\p{L}\p{M}.\'’–-]+)+$/iu', $name) === 1) {
                $people[] = $name;
            }
        }

        return $people;
    }

    /**
     * The form two spellings of one name share.
     */
    public static function normalize(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($name, 'UTF-8')) ?? '');
    }
}
