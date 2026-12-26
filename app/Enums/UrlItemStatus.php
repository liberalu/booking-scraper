<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Values of scrape_url_items.status.
 */
enum UrlItemStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Done = 'done';
    case Failed = 'failed';

    public const array ALL = [self::Pending->value, self::Processing->value, self::Done->value, self::Failed->value];
    public const array FINISHED = [self::Done->value, self::Failed->value];
}
