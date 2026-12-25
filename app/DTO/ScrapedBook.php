<?php

declare(strict_types=1);

namespace App\DTO;

use App\Repositories\DatabaseRow;

/**
 * What one scrape reported about a listing. Null means the page did not say.
 */
final readonly class ScrapedBook
{
    /**
     * @param list<string>|null   $categories
     * @param numeric-string|null $price
     * @param numeric-string|null $priceOriginal
     * @param numeric-string|null $rating
     */
    private function __construct(
        public ?string $sku,
        public ?string $type,
        public ?string $author,
        public ?string $isbn,
        public ?string $publisher,
        public ?int $year,
        public ?string $format,
        public ?string $description,
        public ?string $imageUrl,
        public ?array $categories,
        public ?string $price,
        public ?string $priceOriginal,
        public ?string $plannedAvailabilityDate,
        public ?string $rating,
        public ?int $reviewCount,
        public bool $inStock,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function from(array $data): self
    {
        $row = DatabaseRow::from($data);

        return new self(
            sku: $row->nullableString('sku'),
            type: $row->nullableString('type'),
            author: $row->nullableString('author'),
            isbn: $row->nullableString('isbn'),
            publisher: $row->nullableString('publisher'),
            year: $row->nullableInt('year'),
            format: $row->nullableString('format'),
            description: $row->nullableString('description'),
            imageUrl: $row->nullableString('image_url'),
            categories: self::strings($row->value('categories')),
            price: self::numeric($row->value('price')),
            priceOriginal: self::numeric($row->value('price_original')),
            plannedAvailabilityDate: $row->nullableString('planned_availability_date'),
            rating: self::numeric($row->value('rating')),
            reviewCount: $row->nullableInt('review_count'),
            inStock: $row->nullableBool('in_stock') ?? true,
        );
    }

    /**
     * Columns whose changes are kept in shop_book_changes, in the order they are recorded.
     *
     * @return array<string, string|int|null>
     */
    public function trackedColumns(): array
    {
        return [
            'author' => $this->author,
            'sku' => $this->sku,
            'isbn' => $this->isbn,
            'publisher' => $this->publisher,
            'year' => $this->year,
            'format' => $this->format,
            'description' => $this->description,
        ];
    }

    /**
     * @return array<string, string|int|list<string>|null>
     */
    public function untrackedColumns(): array
    {
        return [
            'image_url' => $this->imageUrl,
            'categories' => $this->categories,
            'price' => $this->price,
            'price_original' => $this->priceOriginal,
            'planned_availability_date' => $this->plannedAvailabilityDate,
            'rating' => $this->rating,
            'review_count' => $this->reviewCount,
        ];
    }

    /**
     * @return numeric-string|null
     */
    private static function numeric(mixed $value): ?string
    {
        if (is_string($value) && is_numeric($value)) {
            return $value;
        }
        if (is_int($value) || (is_float($value) && is_finite($value))) {
            return (string) $value;
        }

        return null;
    }

    /**
     * @return list<string>|null
     */
    private static function strings(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
