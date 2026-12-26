<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Values of scrape_failures.error_reason.
 */
final class FailureReason
{
    public const string RUN_ABORTED = 'run_aborted';
    public const string STUCK_IN_PROCESSING = 'stuck_in_processing';
    public const string SUBDIVISION_5XX = 'subdivision_5xx';
    public const string PERSIST_ERROR = 'persist_error';
    private const string TRANSPORT_ERROR = 'transport_error';

    /**
     * @param ?int $httpStatus null when the request got no answer at all
     */
    public static function fetch(?int $httpStatus): string
    {
        return $httpStatus === null ? self::TRANSPORT_ERROR : "http_{$httpStatus}";
    }
}
