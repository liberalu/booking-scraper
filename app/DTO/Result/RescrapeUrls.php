<?php

declare(strict_types=1);

namespace App\DTO\Result;

/**
 * What the dashboard hands to a scan of the affected pages.
 */
final readonly class RescrapeUrls
{
    /**
     * @param list<string> $urls
     */
    public function __construct(
        public array $urls,
    ) {
    }

    /**
     * @return array{urls: string, count: int}
     */
    public function toArray(): array
    {
        return [
            'urls' => implode(',', $this->urls),
            'count' => count($this->urls),
        ];
    }
}
