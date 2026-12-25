<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Issues\CrawlerIssueType;

/**
 * Checks a book's properties against the shop's [attributes] block.
 *
 * @phpstan-import-type AttributeSchema from CrawlerTypes
 */
final readonly class AttributeValidator
{
    /**
     * @param AttributeSchema $schema
     */
    public function __construct(
        private array $schema,
        private IssueBuffer $issues,
    ) {
    }

    public function check(mixed $properties, string $url): void
    {
        foreach (is_array($properties) ? $properties : [] as $key => $value) {
            if (!is_string($key) || !in_array($key, $this->schema['allowed_keys'], true)) {
                $this->issues->add(
                    CrawlerIssueType::AttributeUnknownKey,
                    'properties',
                    $url,
                    $key . '=' . RawValue::display($value),
                );

                continue;
            }
            $rule = $this->schema['rules'][$key] ?? null;
            if ($rule !== null && $value !== null) {
                $this->checkRule($rule, $key, $value, $url);
            }
        }
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function checkRule(array $rule, string $key, mixed $value, string $url): void
    {
        $text = RawValue::scalar($value);
        if ($text === null) {
            $this->issues->add(CrawlerIssueType::AttributeInvalidValue, $key, $url, 'value is not scalar');

            return;
        }

        $enum = $rule['enum'] ?? null;
        if (is_array($enum) && array_all($enum, static fn (mixed $allowed): bool => is_string($allowed)) && !in_array($text, $enum, true)) {
            $this->issues->add(CrawlerIssueType::AttributeInvalidValue, $key, $url, "not in enum: {$text}");
        }

        $pattern = $rule['pattern'] ?? null;
        if (is_string($pattern) && preg_match('/^(?:' . $pattern . ')$/u', $text) !== 1) {
            $this->issues->add(CrawlerIssueType::AttributeInvalidValue, $key, $url, "pattern mismatch: {$text}");
        }
    }
}
