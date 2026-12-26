<?php

declare(strict_types=1);

namespace App\Parsers;

use Symfony\Component\DomCrawler\Crawler;

/**
 * Reads text out of a shop's markup; blank text is null.
 */
final class Html
{
    /**
     * Decodes entities and trims, keeping the whitespace inside.
     */
    public static function text(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $trimmed = preg_replace('/^\s+|\s+$/u', '', $decoded) ?? '';

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Decodes entities and folds every run of whitespace into one space.
     */
    public static function singleLine(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $cleaned = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $cleaned = trim(preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned);

        return $cleaned === '' ? null : $cleaned;
    }

    public static function nodeText(Crawler $node): ?string
    {
        $text = $node->text('');

        return $text === '' ? null : $text;
    }

    public static function metaContent(string $html, string $property): ?string
    {
        $pattern = sprintf(
            '/<meta[^>]+property=["\']%s["\'][^>]+content=["\']([^"\']*)["\']/i',
            $property,
        );

        return preg_match($pattern, $html, $match) === 1 ? self::singleLine($match[1]) : null;
    }

    public static function firstGroup(string $pattern, string $text): ?string
    {
        return preg_match($pattern, $text, $match) === 1 ? trim($match[1]) : null;
    }

    public static function firstInteger(string $pattern, string $text): ?int
    {
        $group = self::firstGroup($pattern, $text);

        return $group === null ? null : (int) $group;
    }
}
