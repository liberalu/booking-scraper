<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\RunPhase;
use App\Enums\RunStatus;
use App\Enums\ScanMode;
use App\Models\ScrapeRun;
use App\Models\ScrapeRunEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;

final class RunPresenter
{
    public const string NOTHING = '—';

    /**
     * Close reasons of a run someone stopped. The same list is STOP_REASONS in hf-ui.jsx.
     */
    private const array STOP_REASONS = ['stopped', 'stopped_by_operator', 'stop_timeout'];

    /**
     * The run's status, with a deliberate stop told apart from a failure; the database saves both as failed.
     */
    public static function outcome(string $status, ?string $closeReason): string
    {
        return $status === RunStatus::Failed->value && in_array($closeReason, self::STOP_REASONS, true)
            ? 'stopped'
            : $status;
    }

    /**
     * @return array<string, bool|float|int|string|null>
     */
    public static function toArray(
        ScrapeRun $run,
        ?int $terminalCount = null,
        int $validationIssues = 0,
        ?int $itemsAdded = null,
        ?int $itemsUpdated = null,
        bool $rescrape = false,
    ): array {
        [$phaseType, $phaseMode] = self::parsePhase($run->phase);
        if ($phaseType === RunPhase::Scan->value && $rescrape) {
            $phaseMode = ScanMode::Full->value;
        }

        $added = $itemsAdded ?? $run->items_added;
        $updated = $itemsUpdated ?? $run->items_updated;

        $startedH = 0.0;
        if ($run->started_at !== null) {
            $startedH = Date::now('UTC')->diffInSeconds($run->started_at, true) / 3600;
        }

        return [
            'id' => $run->id,
            'shop' => $run->shop->name,
            'phase' => $run->phase,
            'phase_type' => $phaseType,
            'phase_mode' => $phaseMode,
            'status' => $run->status,
            'progress' => self::progress($run, $terminalCount),
            'items' => $added + $updated,
            'items_added' => $added,
            'items_updated' => $updated,
            'errors' => $run->error_count,
            'errors_4xx' => $run->errors_4xx,
            'errors_5xx' => $run->errors_5xx,
            'validation_issues' => $validationIssues,
            'elapsed' => self::elapsed($run),
            'started_ago' => self::relative($run->started_at),
            'started' => self::relative($run->started_at),
            'started_at' => self::iso($run->started_at),
            'finished_at' => self::iso($run->finished_at),
            'urls_total' => $run->urls_total,
            'urls_processed' => $run->urls_processed,
            'type' => 'full',
            'by' => self::NOTHING,
            'startedH' => round($startedH, 2),
            'close_reason' => $run->close_reason,
        ];
    }

    /**
     * @return array{string, string}
     */
    public static function parsePhase(string $phase): array
    {
        [$type, $strategy] = RunPhase::split($phase);

        return $type === RunPhase::Discover->value || in_array($type, RunPhase::OFFLINE, true)
            ? [$type, $strategy]
            : [RunPhase::Scan->value, ScanMode::Delta->value];
    }

    public static function progress(ScrapeRun $run, ?int $terminalCount = null): int
    {
        if ($run->status === RunStatus::Completed->value) {
            return 100;
        }
        if ($run->urls_total === null || $run->urls_total <= 0) {
            return 0;
        }
        $processed = $terminalCount ?? $run->urls_processed;

        return min(99, (int) ($processed / $run->urls_total * 100));
    }

    public static function elapsed(ScrapeRun $run): string
    {
        $start = $run->started_at;
        if ($start === null) {
            return self::NOTHING;
        }
        $end = $run->finished_at ?? Date::now('UTC');

        return self::duration($start->diffInSeconds($end, true));
    }

    public static function duration(?float $seconds): string
    {
        if ($seconds === null) {
            return self::NOTHING;
        }
        $secs = (int) $seconds;
        $s = $secs % 60;
        $m = intdiv($secs, 60) % 60;
        $h = intdiv($secs, 3600);

        if ($h > 0) {
            return $m > 0 ? "{$h}h {$m}m" : "{$h}h";
        }
        if ($m > 0) {
            return $s > 0 ? "{$m}m {$s}s" : "{$m}m";
        }

        return "{$s}s";
    }

    /**
     * How the shop's latest run ended.
     */
    public static function lastStatus(?ScrapeRun $run): string
    {
        return $run instanceof ScrapeRun ? self::outcome($run->status, $run->close_reason) : self::NOTHING;
    }

    /**
     * @return array{id: int, event_type: string, created_at: string|null, actor: string|null, payload: array<mixed>|null}
     */
    public static function event(ScrapeRunEvent $event): array
    {
        return [
            'id' => $event->id,
            'event_type' => $event->event_type,
            'created_at' => self::iso($event->created_at),
            'actor' => $event->actor,
            'payload' => $event->payload,
        ];
    }

    public static function relative(?CarbonInterface $dt): string
    {
        if (!$dt instanceof CarbonInterface) {
            return self::NOTHING;
        }

        $s = max(0, (int) Date::now('UTC')->diffInSeconds($dt, true));
        if ($s < 60) {
            return 'just now';
        }
        $m = intdiv($s, 60);
        if ($m < 60) {
            return "{$m}m ago";
        }
        $h = intdiv($m, 60);
        if ($h < 24) {
            return "{$h}h ago";
        }
        $d = intdiv($h, 24);
        if ($d < 7) {
            return "{$d}d ago";
        }
        $w = intdiv($d, 7);
        if ($w < 5) {
            return "{$w}w ago";
        }
        $mo = intdiv($d, 30);
        if ($mo < 12) {
            return "{$mo}mo ago";
        }

        return intdiv($d, 365) . 'y ago';
    }

    public static function iso(?CarbonInterface $dt): ?string
    {
        if (!$dt instanceof CarbonInterface) {
            return null;
        }

        $utc = $dt->utc();

        return $utc->micro === 0
            ? $utc->format('Y-m-d\TH:i:sP')
            : $utc->format('Y-m-d\TH:i:s.uP');
    }
}
