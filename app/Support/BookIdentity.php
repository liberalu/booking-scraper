<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Tells two books that share an ISBN from two descriptions of one book. Publishers of the
 * nineties printed one ISBN on several books, so the number alone does not decide.
 */
final class BookIdentity
{
    private const float SAME_TITLE_PERCENT = 50.0;
    private const float SAME_SURNAME_PERCENT = 85.0;

    /**
     * "Weider" and "Вейдер" are one surname, though half its letters differ once transliterated.
     */
    private const float SAME_TRANSLITERATED_SURNAME_PERCENT = 60.0;

    /**
     * True only when nothing connects them: other titles and not one person in common.
     * Titles in two scripts may be a translation, and a side naming nobody proves nothing.
     *
     * @param list<string> $people     "Surname, Name (years)"
     * @param list<string> $otherPeople
     */
    public static function areDifferentBooks(string $title, array $people, string $otherTitle, array $otherPeople): bool
    {
        $surnames = self::surnames($people);
        $otherSurnames = self::surnames($otherPeople);
        if ($surnames === [] || $otherSurnames === [] || !self::isSameScript($title, $otherTitle)) {
            return false;
        }

        return !self::isSameTitle(self::letters($title), self::letters($otherTitle))
            && !array_any($surnames, static fn (string $surname): bool => array_any(
                $otherSurnames,
                static fn (string $other): bool => self::isSameSurname($surname, $other),
            ));
    }

    private static function isSameSurname(string $surname, string $other): bool
    {
        return self::similarity(self::letters($surname), self::letters($other)) >= (
            self::isSameScript($surname, $other)
                ? self::SAME_SURNAME_PERCENT
                : self::SAME_TRANSLITERATED_SURNAME_PERCENT
        );
    }

    private static function isSameTitle(string $title, string $other): bool
    {
        return str_contains($title, $other) || str_contains($other, $title)
            || self::similarity($title, $other) >= self::SAME_TITLE_PERCENT;
    }

    private static function similarity(string $text, string $other): float
    {
        similar_text($text, $other, $percent);

        return $percent;
    }

    /**
     * Without those of an alphabet nothing here can transliterate.
     *
     * @param  list<string> $people
     * @return array<int, string>
     */
    private static function surnames(array $people): array
    {
        return array_filter(
            array_map(static fn (string $name): string => Str::before($name, ','), $people),
            static fn (string $surname): bool => self::letters($surname) !== '',
        );
    }

    private static function isSameScript(string $text, string $other): bool
    {
        return preg_match('/\p{Latin}/u', $text) === preg_match('/\p{Latin}/u', $other);
    }

    /**
     * One alphabet, so that a transliterated name compares and similar_text() counts letters, not bytes.
     */
    private static function letters(string $text): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower(Str::transliterate($text, ''))) ?? '';
    }
}
