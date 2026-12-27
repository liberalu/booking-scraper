<?php

declare(strict_types=1);

namespace App\DTO;

/**
 * What a shop's parser read from one product page or one listing card.
 */
final readonly class ParsedProduct
{
    /**
     * Set when the price was left out on purpose, so that nobody reports it missing.
     */
    public const string PRICE_LEFT_OUT = '_price_left_out';

    /**
     * The volumes of a multi-volume library record, each with a record of its own.
     */
    public const string VOLUME_URLS = '_part_urls';

    private const string CANONICAL_BOOK = 'book';

    /**
     * @param array<string, mixed> $fields only what the page said: a missing key is not the same as null
     */
    public function __construct(
        public array $fields,
    ) {
    }

    public function url(): ?string
    {
        return $this->text('url');
    }

    public function title(): ?string
    {
        return $this->text('title');
    }

    public function isBook(): bool
    {
        return ($this->fields['is_book_product'] ?? null) === true;
    }

    /**
     * Not the opposite of isBook(): a listing card often does not tell.
     */
    public function isRuledOutAsBook(): bool
    {
        return ($this->fields['is_book_product'] ?? null) === false;
    }

    /**
     * A library record, which describes the book itself and not a shop's offer.
     */
    public function isCanonicalBook(): bool
    {
        return ($this->fields['_emit_as'] ?? null) === self::CANONICAL_BOOK;
    }

    public function hasPrice(): bool
    {
        return ($this->fields['price'] ?? null) !== null;
    }

    public function isOutOfStock(): bool
    {
        return ($this->fields['in_stock'] ?? null) === false;
    }

    /**
     * @param string $key one of the ProductParser::REASON_* keys
     */
    public function hasReason(string $key): bool
    {
        $reasons = $this->fields['book_score_reasons'] ?? null;

        return is_array($reasons)
            && array_any($reasons, static fn (mixed $reason): bool => is_array($reason) && ($reason['key'] ?? null) === $key);
    }

    public function property(string $name): mixed
    {
        $properties = $this->fields['properties'] ?? null;

        return is_array($properties) ? $properties[$name] ?? null : null;
    }

    /**
     * For a source that is known to state a wrong price.
     */
    public function withoutPrice(): self
    {
        $fields = $this->fields;
        unset($fields['price'], $fields['price_original']);
        $fields[self::PRICE_LEFT_OUT] = true;

        return new self($fields);
    }

    private function text(string $field): ?string
    {
        $value = $this->fields[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
