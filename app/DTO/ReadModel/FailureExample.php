<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

final readonly class FailureExample
{
    private const int MAX_DETAIL_LENGTH = 4000;

    public function __construct(
        public string $url,
        public ?string $errorDetail,
    ) {
    }

    /**
     * @return array{url: string, error_detail: string|null}
     */
    public function toArray(): array
    {
        return [
            'url' => $this->url,
            'error_detail' => $this->errorDetail === null ? null : mb_substr($this->errorDetail, 0, self::MAX_DETAIL_LENGTH),
        ];
    }
}
