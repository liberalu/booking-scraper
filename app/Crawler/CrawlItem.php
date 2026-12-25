<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Discovery\UrlSource;

/**
 * The payloads spiders hand to PersistItemProcessor.
 *
 * @phpstan-import-type ParsedItem from CrawlerTypes
 * @phpstan-type Payload array{kind: string, url: string, ...<string, mixed>}
 */
final class CrawlItem
{
    /**
     * @return Payload
     */
    public static function url(string $url, UrlSource $source): array
    {
        return [
            'kind' => ItemKind::Url->value,
            'url' => $url,
            'source' => $source->value,
        ];
    }

    /**
     * @param ParsedItem $parsed
     * @return Payload
     */
    public static function book(string $url, array $parsed): array
    {
        return [
            'kind' => ItemKind::Book->value,
            'url' => $url,
            'parsed' => $parsed,
        ];
    }

    /**
     * @param ParsedItem $parsed
     * @return Payload
     */
    public static function canonical(string $url, array $parsed): array
    {
        return [
            'kind' => ItemKind::Canonical->value,
            'url' => $url,
            'parsed' => $parsed,
        ];
    }

    /**
     * @param ParsedItem $parsed
     * @return Payload
     */
    public static function nonProduct(string $url, array $parsed): array
    {
        return [
            'kind' => ItemKind::NonProduct->value,
            'url' => $url,
            'book_score' => $parsed['book_score'] ?? 0,
            'book_score_reasons' => $parsed['book_score_reasons'] ?? [],
        ];
    }

    /**
     * @return Payload
     */
    public static function unreachable(string $url, int $httpStatus): array
    {
        return [
            'kind' => ItemKind::Unreachable->value,
            'url' => $url,
            'http_status' => $httpStatus,
        ];
    }
}
