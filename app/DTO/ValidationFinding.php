<?php

declare(strict_types=1);

namespace App\DTO;

use App\Issues\ValidatorIssueType;
use App\Models\ShopBook;

final readonly class ValidationFinding
{
    public function __construct(
        public ValidatorIssueType $type,
        public int $shopBookId,
        public string $url,
        public ?string $rawValue,
    ) {
    }

    public static function on(ShopBook $book, ValidatorIssueType $type, ?string $rawValue = null): self
    {
        return new self($type, $book->id, $book->url, $rawValue);
    }

    /**
     * @return array{shop_book_id: int, url: string, field: string, issue: string, raw_value: string|null, initial_state: string}
     */
    public function toArray(): array
    {
        return [
            'shop_book_id' => $this->shopBookId,
            'url' => $this->url,
            'field' => $this->type->field(),
            'issue' => $this->type->value,
            'raw_value' => $this->rawValue,
            'initial_state' => $this->type->initialState()->value,
        ];
    }
}
