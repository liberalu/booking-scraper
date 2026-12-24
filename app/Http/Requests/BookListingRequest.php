<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\DTO\Request\BookListingInput;

final class BookListingRequest extends ApiFormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'url' => ['required', 'string', 'max:2000', 'url:http,https'],
        ];
    }

    public function toDto(): BookListingInput
    {
        $this->validated();

        return new BookListingInput($this->string('url')->toString());
    }
}
