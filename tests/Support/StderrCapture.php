<?php

declare(strict_types=1);

namespace Tests\Support;

use php_user_filter;
use RuntimeException;
use StreamBucket;

/**
 * Swallows what the code under test writes to STDERR and hands it back.
 */
final class StderrCapture extends php_user_filter
{
    private const string NAME = 'tests.stderr-capture';

    private static string $written = '';

    /**
     * @param resource $in
     * @param resource $out
     * @param int $consumed
     */
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while (($bucket = stream_bucket_make_writeable($in)) instanceof StreamBucket) {
            self::$written .= $bucket->data;
            $consumed += $bucket->datalen;
        }

        return PSFS_FEED_ME;
    }

    /**
     * @param callable(): void $action
     */
    public static function during(callable $action): string
    {
        if (!in_array(self::NAME, stream_get_filters(), true)) {
            stream_filter_register(self::NAME, self::class);
        }
        self::$written = '';
        $filter = stream_filter_append(STDERR, self::NAME, STREAM_FILTER_WRITE);
        if ($filter === false) {
            throw new RuntimeException('could not attach to STDERR');
        }

        try {
            $action();
        } finally {
            stream_filter_remove($filter);
        }

        return self::$written;
    }
}
