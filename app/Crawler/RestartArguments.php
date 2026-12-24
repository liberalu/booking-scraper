<?php

declare(strict_types=1);

namespace App\Crawler;

/** The `crawler:run` arguments that replace a stalled crawl with the same one. */
final class RestartArguments
{
    private const array DISCOVER_OPTIONS = ['strategy', 'max-pages', 'max-bands', 'cron-job-id'];

    /** Everything else a scan was given is already in the queue it adopts. */
    private const array SCAN_OPTIONS = ['cron-job-id'];

    /**
     * @param  array<string, string>  $options  the stalled process' own options
     * @return list<string>
     */
    public static function for(string $phase, array $options, string $shop, int $runId): array
    {
        $arguments = [$phase, "--shop={$shop}"];
        foreach ($phase === 'scan' ? self::SCAN_OPTIONS : self::DISCOVER_OPTIONS as $name) {
            if (isset($options[$name])) {
                $arguments[] = "--{$name}={$options[$name]}";
            }
        }
        if ($phase === 'scan') {
            $arguments[] = "--adopt-run-id={$runId}";
        }

        return $arguments;
    }
}
