<?php

declare(strict_types=1);

namespace App\Support;

use App\Discovery\UrlType;
use App\Models\DiscoveredUrl;

final class UrlPresenter
{
    public const string STATUS_OK = 'ok';
    public const string STATUS_ERROR = 'error';

    /**
     * @return array<string, bool|int|string|null>
     */
    public static function toArray(DiscoveredUrl $url): array
    {
        return [
            'id' => $url->id,
            'url' => $url->url,
            'shop' => $url->shop->name,
            'url_type' => $url->url_type !== '' ? $url->url_type : UrlType::Unknown->value,
            'source' => $url->source !== null && $url->source !== '' ? $url->source : RunPresenter::NOTHING,
            'fail_count' => $url->fail_count,
            'status' => $url->isFailing() ? self::STATUS_ERROR : self::STATUS_OK,
            'first_seen_at' => RunPresenter::iso($url->first_seen_at),
            'last_seen_ago' => RunPresenter::relative($url->last_seen_at),
            'last_scraped_ago' => RunPresenter::relative($url->last_seen_at),
            'discovered_ago' => RunPresenter::relative($url->first_seen_at),
            'book_title' => $url->shopBook->title ?? RunPresenter::NOTHING,
            'book_id' => $url->shopBook?->id,
            'book_score' => $url->classification?->book_score,
            'is_book' => $url->classification?->is_book_product,
        ];
    }
}
