<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\DTO\Request\BookUpdateInput;

/**
 * A full replacement: every field must be present, so a forgotten one cannot blank the book.
 */
final class BookUpdateRequest extends ApiFormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:1000'],
            'isbns' => ['present', 'array', 'max:50'],
            'isbns.*' => ['required', 'string', 'max:32'],
            'year' => ['present', 'nullable', 'integer', 'between:1000,2100'],
            'authors' => ['present', 'array', 'max:100'],
            'authors.*' => ['required', 'string', 'max:1000'],
            'publisher' => ['present', 'nullable', 'string', 'max:500'],
        ];
    }

    public function toDto(): BookUpdateInput
    {
        $this->validated();

        return new BookUpdateInput(
            title: $this->string('title')->toString(),
            isbns: $this->strings('isbns'),
            year: $this->filled('year') ? $this->integer('year') : null,
            authors: $this->strings('authors'),
            publisher: $this->string('publisher')->toString(),
        );
    }

    /**
     * @return list<string>
     */
    private function strings(string $key): array
    {
        return array_values(array_filter($this->array($key), is_string(...)));
    }
}
