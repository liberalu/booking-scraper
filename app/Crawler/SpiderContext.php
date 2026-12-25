<?php

declare(strict_types=1);

namespace App\Crawler;

/**
 * Typed reads of the untyped context Roach hands a spider.
 */
final readonly class SpiderContext
{
    /**
     * @param array<mixed> $values
     */
    public function __construct(
        private array $values,
    ) {
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->values[$key] ?? null;

        return is_string($value) ? $value : $default;
    }

    public function int(string $key): ?int
    {
        $value = $this->values[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * @return list<string>
     */
    public function strings(string $key): array
    {
        $values = $this->values[$key] ?? null;

        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }

    /**
     * @return array<string, true> the keys whose value is true
     */
    public function set(string $key): array
    {
        $values = $this->values[$key] ?? null;
        $set = [];
        foreach (is_array($values) ? $values : [] as $name => $value) {
            if (is_string($name) && $value === true) {
                $set[$name] = true;
            }
        }

        return $set;
    }
}
