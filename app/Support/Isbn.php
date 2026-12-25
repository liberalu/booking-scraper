<?php

declare(strict_types=1);

namespace App\Support;

final class Isbn
{
    private const string ISBN_13 = '/^97[89]\d{10}$/D';
    private const string ISBN_10 = '/^\d{9}[\dX]$/D';
    private const array DOUBLE_PREFIXED = ['9789789', '9799789', '9799979'];

    public static function normalize(?string $raw): string
    {
        return strtoupper(preg_replace('/[\s-]+/u', '', $raw ?? '') ?? '');
    }

    /**
     * Operator input to its stored form, or null when it is not shaped like an ISBN.
     */
    public static function parse(string $raw): ?string
    {
        $cleaned = self::normalize($raw);

        return preg_match('/^(?:\d{9}[\dX]|\d{13})$/D', $cleaned) === 1 ? $cleaned : null;
    }

    /**
     * The first valid ISBN printed in free text, as an ISBN-13.
     */
    public static function firstIn(string $text): ?string
    {
        preg_match_all('/(?<![\d-])\d[\d-]{8,16}[\dXx](?![\d-])/', $text, $candidates);
        $isbn = array_find($candidates[0], self::isValid(...));

        return self::toIsbn13($isbn);
    }

    public static function isValid(?string $raw): bool
    {
        $cleaned = self::normalize($raw);

        if (preg_match(self::ISBN_13, $cleaned) === 1) {
            if (in_array(substr($cleaned, 0, 7), self::DOUBLE_PREFIXED, true)) {
                return false;
            }

            return self::checksum13($cleaned) % 10 === 0;
        }

        if (preg_match(self::ISBN_10, $cleaned) === 1) {

            if (in_array(substr($cleaned, 0, 3), ['978', '979'], true)) {
                return false;
            }

            return self::checksum10($cleaned) % 11 === 0;
        }

        return false;
    }

    public static function toIsbn13(?string $raw): ?string
    {
        $cleaned = self::normalize($raw);
        if (preg_match(self::ISBN_13, $cleaned) === 1) {
            return $cleaned;
        }
        if (preg_match(self::ISBN_10, $cleaned) === 1) {
            if (in_array(substr($cleaned, 0, 3), ['978', '979'], true)) {
                return null;
            }
            $body = '978' . substr($cleaned, 0, 9);

            return $body . ((10 - self::checksum13($body) % 10) % 10);
        }

        return null;
    }

    public static function toIsbn10(?string $raw): ?string
    {
        $cleaned = self::normalize($raw);
        if (preg_match(self::ISBN_10, $cleaned) === 1) {
            return $cleaned;
        }
        if (preg_match(self::ISBN_13, $cleaned) === 1) {
            if (!str_starts_with($cleaned, '978')) {
                return null;
            }
            $body = substr($cleaned, 3, 9);
            $check = (11 - self::checksum10($body) % 11) % 11;

            return $body . ($check === 10 ? 'X' : $check);
        }

        return null;
    }

    private static function checksum13(string $digits): int
    {
        $total = 0;
        foreach (str_split($digits) as $i => $d) {
            $total += self::digitValue($d) * ($i % 2 === 0 ? 1 : 3);
        }

        return $total;
    }

    private static function checksum10(string $digits): int
    {
        $total = 0;
        foreach (str_split($digits) as $i => $d) {
            $total += self::digitValue($d) * (10 - $i);
        }

        return $total;
    }

    private static function digitValue(string $digit): int
    {
        return $digit === 'X' ? 10 : (int) $digit;
    }
}
