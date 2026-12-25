<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class BookListItem
{
    /**
     * @param list<string> $authors
     */
    public function __construct(
        public int $id,
        public string $title,
        public ?int $year,
        public string $dataSource,
        public ?string $libisCode,
        public ?string $publisher,
        public ?string $primaryIsbn,
        public array $authors,
        public int $shopCount,
        public ?float $priceMin,
        public ?float $priceMax,
        public bool $hasConflicts,
    ) {
    }

    /**
     * @return array<string, bool|float|int|list<string>|string|null>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'year' => $this->year,
            'data_source' => $this->dataSource,
            'libis_code' => $this->libisCode,
            'publisher' => $this->publisher,
            'primary_isbn' => $this->primaryIsbn,
            'authors' => $this->authors,
            'shop_count' => $this->shopCount,
            'price_min' => $this->priceMin,
            'price_max' => $this->priceMax,
            'has_conflicts' => $this->hasConflicts,
        ];
    }
}
