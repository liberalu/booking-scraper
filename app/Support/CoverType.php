<?php

declare(strict_types=1);

namespace App\Support;

use Normalizer;

final class CoverType
{
    private const array CANONICAL = [
        'hardcover', 'paperback', 'ebook', 'audiobook', 'cd', 'dvd', 'book',
    ];

    public static function toFormat(?string $coverType): ?string
    {
        if ($coverType === null || $coverType === '') {
            return null;
        }
        foreach (explode(',', $coverType) as $segment) {
            $mapped = self::mapSegment($segment);
            if ($mapped !== null) {
                return $mapped;
            }
        }

        return null;
    }

    public static function stripDiacritics(string $s): string
    {
        $nfd = normalizer_normalize($s, Normalizer::FORM_D);

        return preg_replace('/\p{Mn}/u', '', $nfd === false ? $s : $nfd) ?? $s;
    }

    private static function mapSegment(string $segment): ?string
    {
        $lower = mb_strtolower(trim($segment), 'UTF-8');
        if (in_array($lower, self::CANONICAL, true)) {
            return $lower;
        }

        $stripped = self::stripDiacritics($lower);

        if (str_contains($stripped, 'puskie')) {
            return 'hardcover';
        }
        if (str_contains($stripped, 'kiet') || preg_match('/\bketi\b/u', $stripped) === 1) {
            return 'hardcover';
        }
        if (str_contains($stripped, 'minkst')) {
            return 'paperback';
        }

        return null;
    }
}
