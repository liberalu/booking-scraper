<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Books\ShopBookType;
use App\DTO\ParsedProduct;
use App\DTO\ValidatedItem;
use App\Issues\CrawlerIssueType;
use App\Support\Isbn;
use App\Support\Markdown;

/**
 * @phpstan-import-type ParsedItem from CrawlerTypes
 * @phpstan-import-type AttributeSchema from CrawlerTypes
 */
final class ItemValidator
{
    private const int MIN_YEAR = 1800;
    private const int MAX_YEAR = 2030;
    private const int MIN_TITLE_LENGTH = 2;
    private const int MAX_TITLE_LENGTH = 300;
    private const int EXCERPT_LENGTH = 100;
    private const string HTML_TAG = '/<[a-zA-Z\/][^>]*>/';
    private const array PAGED_FORMATS = ['book', 'hardcover', 'paperback'];

    /**
     * What shops print for "no author", alone or as one name of a comma-separated list.
     */
    private const string NO_AUTHOR = '/(?:^|,)\s*n[eė]ra autoriaus\s*(?=,|$)/iu';

    /**
     * @param  ParsedItem  $parsed
     * @param  AttributeSchema|null  $attributeSchema
     */
    public static function apply(
        array $parsed,
        string $url,
        ?array $attributeSchema = null,
        IssueBuffer $issues = new IssueBuffer(),
    ): ValidatedItem {
        $parsed = self::scrubEncoding($parsed);

        if (($parsed['price'] ?? null) !== null) {
            $price = self::decimal($parsed['price']);
            if ($price === null) {
                $rawPrice = RawValue::display($parsed['price']);
                $issues->add(CrawlerIssueType::InvalidPrice, 'price', $url, $rawPrice);

                return new ValidatedItem($parsed, "Invalid price: {$rawPrice}");
            }
            $parsed['price'] = $price;
        }
        $parsed = self::normaliseOriginalPrice($parsed, $url, $issues);
        self::checkPriceAnomalies($parsed, $url, $issues);

        $description = $parsed['description'] ?? null;
        if (is_string($description) && str_contains($description, '<') && str_contains($description, '>')) {
            $parsed['description'] = Markdown::fromHtml($description);
        }

        if (($parsed['title'] ?? null) === null || $parsed['title'] === '') {
            $issues->add(CrawlerIssueType::MissingTitle, 'title', $url);

            return new ValidatedItem($parsed, 'Missing title');
        }

        $parsed = self::validateYear($parsed, $url, $issues);
        $parsed = self::normaliseIsbn($parsed, $url, $issues);
        $parsed = self::trimNames($parsed);

        if (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
            $issues->add(CrawlerIssueType::InvalidUrl, 'url', $url);

            return new ValidatedItem($parsed, "Invalid URL: {$url}");
        }

        self::checkContentQuality($parsed, $url, $issues);
        self::checkFormatConsistency($parsed, $url, $issues);
        if ($attributeSchema !== null) {
            (new AttributeValidator($attributeSchema, $issues))->check($parsed['properties'] ?? null, $url);
        }

        return new ValidatedItem($parsed);
    }

    /**
     * @param  ParsedItem  $parsed
     * @return ParsedItem
     */
    private static function normaliseOriginalPrice(array $parsed, string $url, IssueBuffer $issues): array
    {
        $raw = $parsed['price_original'] ?? null;
        if ($raw === null) {
            return $parsed;
        }

        $parsed['price_original'] = self::decimal($raw);
        if ($parsed['price_original'] === null) {
            $issues->add(CrawlerIssueType::InvalidPriceOriginal, 'price_original', $url, RawValue::display($raw));
        }

        return $parsed;
    }

    /**
     * @param  ParsedItem  $parsed
     * @return ParsedItem
     */
    private static function normaliseIsbn(array $parsed, string $url, IssueBuffer $issues): array
    {
        $raw = $parsed['isbn'] ?? null;
        if ($raw === null) {
            return $parsed;
        }

        $isbn = RawValue::scalar($raw);
        if ($isbn !== null && Isbn::isValid($isbn)) {
            $parsed['isbn'] = Isbn::normalize($isbn);
        } else {
            $issues->add(CrawlerIssueType::InvalidIsbn, 'isbn', $url, RawValue::display($raw));
            $parsed['isbn'] = null;
        }

        return $parsed;
    }

    /**
     * @param  ParsedItem  $parsed
     * @return ParsedItem
     */
    private static function trimNames(array $parsed): array
    {
        foreach (['title', 'author', 'publisher'] as $field) {
            if (is_string($parsed[$field] ?? null)) {
                $trimmed = trim($parsed[$field]);
                $parsed[$field] = $trimmed !== '' ? $trimmed : null;
            }
        }
        if (is_string($parsed['author'] ?? null)) {
            $author = trim((string) preg_replace(self::NO_AUTHOR, '', $parsed['author']), ', ');
            $parsed['author'] = $author !== '' ? $author : null;
        }

        return $parsed;
    }

    /**
     * @param ParsedItem $parsed
     */
    private static function checkPriceAnomalies(array $parsed, string $url, IssueBuffer $issues): void
    {
        $decimalPrice = self::decimal($parsed['price'] ?? null);
        $inStock = $parsed['in_stock'] ?? null;

        if ($decimalPrice === null) {
            if ($inStock !== false && !isset($parsed[ParsedProduct::PRICE_LEFT_OUT])) {
                $issues->add(CrawlerIssueType::MissingPrice, 'price', $url);
            }

            return;
        }

        $numericPrice = (float) $decimalPrice;
        // Publishers give audio recordings away, so only there is a zero a real price.
        $canBeFree = ($parsed['type'] ?? null) === ShopBookType::Audio->value;
        if ($numericPrice === 0.0 && $inStock !== false && !$canBeFree) {
            $issues->add(CrawlerIssueType::ZeroPrice, 'price', $url, $decimalPrice);
        }

        $decimalOriginal = self::decimal($parsed['price_original'] ?? null);
        if ($decimalOriginal > 0.0 && $numericPrice > $decimalOriginal) {
            $issues->add(
                CrawlerIssueType::PriceHigherThanOriginal,
                'price',
                $url,
                "{$decimalPrice}>{$decimalOriginal}",
            );
        }
    }

    /**
     * @param  ParsedItem  $parsed
     * @return ParsedItem
     */
    private static function validateYear(array $parsed, string $url, IssueBuffer $issues): array
    {
        if (!array_key_exists('year', $parsed) || $parsed['year'] === null) {
            return $parsed;
        }
        $before = $parsed['year'];
        $parsed = self::normaliseYear($parsed);
        $after = $parsed['year'];

        self::yearIssue($url, $before, $after, $issues);

        return $parsed;
    }

    private static function yearIssue(
        string $url,
        mixed $before,
        mixed $after,
        IssueBuffer $issues,
    ): void {
        if ($after === null) {
            $issues->add(CrawlerIssueType::InvalidYear, 'year', $url, RawValue::display($before));

            return;
        }
        if (!is_numeric($before) || (int) $before !== $after) {
            $issues->add(CrawlerIssueType::YearPagesSwap, 'year', $url, RawValue::display($before));
        }
    }

    /**
     * @param  ParsedItem  $parsed
     * @return ParsedItem
     */
    private static function normaliseYear(array $parsed): array
    {
        $raw = $parsed['year'];
        if (!is_numeric($raw)) {
            $parsed['year'] = null;

            return $parsed;
        }
        $year = (int) $raw;
        if ($year >= self::MIN_YEAR && $year <= self::MAX_YEAR) {
            $parsed['year'] = $year;

            return $parsed;
        }

        $properties = is_array($parsed['properties'] ?? null) ? $parsed['properties'] : null;
        $pagesValue = null;
        if ($properties !== null && array_key_exists('pages', $properties)) {
            $pagesValue = $properties['pages'];
        } elseif (($parsed['pages'] ?? null) !== null) {
            $pagesValue = $parsed['pages'];
        }

        if (is_numeric($pagesValue)) {
            $pages = (int) $pagesValue;
            if ($pages >= self::MIN_YEAR && $pages <= self::MAX_YEAR) {
                $parsed['year'] = $pages;
                if ($properties !== null && array_key_exists('pages', $properties)) {
                    $properties['pages'] = $year;
                    $parsed['properties'] = $properties;
                } else {
                    $parsed['pages'] = $year;
                }

                return $parsed;
            }
        }

        $parsed['year'] = null;

        return $parsed;
    }

    /**
     * @param ParsedItem $parsed
     */
    private static function checkContentQuality(array $parsed, string $url, IssueBuffer $issues): void
    {

        foreach (['title', 'author'] as $field) {
            $value = $parsed[$field] ?? null;
            if (is_string($value) && preg_match(self::HTML_TAG, $value) === 1) {
                $issues->add(CrawlerIssueType::HtmlInText, $field, $url, mb_substr($value, 0, self::EXCERPT_LENGTH));
            }
        }

        $title = $parsed['title'] ?? null;
        if (!is_string($title)) {
            return;
        }
        $length = mb_strlen($title);
        if ($length < self::MIN_TITLE_LENGTH) {
            $issues->add(CrawlerIssueType::SuspiciousTitle, 'title', $url, $title);
        } elseif ($length > self::MAX_TITLE_LENGTH) {
            $issues->add(CrawlerIssueType::SuspiciousTitle, 'title', $url, "len={$length}");
        }
    }

    /**
     * @param ParsedItem $parsed
     */
    private static function checkFormatConsistency(array $parsed, string $url, IssueBuffer $issues): void
    {
        $format = $parsed['format'] ?? null;
        $properties = is_array($parsed['properties'] ?? null) ? $parsed['properties'] : [];

        if ($format === 'audiobook' && array_key_exists('pages', $properties)) {
            $issues->add(CrawlerIssueType::FormatMismatch, 'format', $url, 'audiobook with pages');
        }
        if (in_array($format, self::PAGED_FORMATS, true) && array_key_exists('duration', $properties)) {
            $issues->add(CrawlerIssueType::FormatMismatch, 'format', $url, "{$format} with duration");
        }
    }

    private static function decimal(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return preg_match('/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/', $trimmed) === 1
            ? $trimmed
            : null;
    }

    /**
     * PostgreSQL rejects the whole row for one invalid byte, and a book that
     * cannot be persisted quietly goes stale. Scrub rather than reject.
     *
     * @param  ParsedItem  $parsed
     * @return ParsedItem
     */
    private static function scrubEncoding(array $parsed): array
    {
        foreach ($parsed as $key => $value) {
            $parsed[$key] = self::scrubValue($value);
        }

        return $parsed;
    }

    private static function scrubValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_check_encoding($value, 'UTF-8') ? $value : mb_scrub($value, 'UTF-8');
        }
        if (is_array($value)) {
            foreach ($value as $key => $nested) {
                $value[$key] = self::scrubValue($nested);
            }
        }

        return $value;
    }
}
