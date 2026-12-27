<?php

declare(strict_types=1);

namespace App\Crawler;

use App\DTO\ParsedProduct;
use App\Enums\ItemKind;
use App\Enums\UrlSource;

/**
 * The payloads spiders hand to PersistItemProcessor.
 *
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
     * @return Payload
     */
    public static function book(string $url, ParsedProduct $parsed): array
    {
        return [
            'kind' => ItemKind::Book->value,
            'url' => $url,
            'parsed' => $parsed->fields,
        ];
    }

    /**
     * @return Payload
     */
    public static function canonical(string $url, ParsedProduct $parsed): array
    {
        return [
            'kind' => ItemKind::Canonical->value,
            'url' => $url,
            'parsed' => $parsed->fields,
        ];
    }

    /**
     * @param  Payload  $item
     * @return list<string>
     */
    public static function volumeUrls(array $item): array
    {
        $parsed = $item['parsed'] ?? null;
        $urls = is_array($parsed) ? $parsed[ParsedProduct::VOLUME_URLS] ?? null : null;

        return is_array($urls) ? array_values(array_filter($urls, is_string(...))) : [];
    }

    /**
     * @return Payload
     */
    public static function nonProduct(string $url, ParsedProduct $parsed): array
    {
        return [
            'kind' => ItemKind::NonProduct->value,
            'url' => $url,
            'book_score' => $parsed->fields['book_score'] ?? 0,
            'book_score_reasons' => $parsed->fields['book_score_reasons'] ?? [],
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
