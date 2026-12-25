<?php

declare(strict_types=1);

namespace App\DTO;

/**
 * One page of a shop's catalogue.
 */
final readonly class ParsedListing
{
    /**
     * @param list<ParsedProduct> $products
     * @param ?int $total products on all pages; null when the shop does not say
     */
    public function __construct(
        public array $products,
        public ?int $total = null,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $products
     */
    public static function of(array $products, ?int $total = null): self
    {
        return new self(
            array_map(static fn (array $fields): ParsedProduct => new ParsedProduct($fields), $products),
            $total,
        );
    }

    /**
     * @return array{products: list<array<string, mixed>>, total: int|null}
     */
    public function toArray(): array
    {
        return [
            'products' => array_map(static fn (ParsedProduct $product): array => $product->fields, $this->products),
            'total' => $this->total,
        ];
    }
}
