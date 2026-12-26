<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

final class QueryString
{
    /**
     * @return array<array-key, string> PHP turns a numeric key into an int
     */
    public static function parse(string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return [];
        }

        $out = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            $parts = explode('=', $pair, 2);
            $out[urldecode($parts[0])] = urldecode($parts[1] ?? '');
        }

        return $out;
    }
}
