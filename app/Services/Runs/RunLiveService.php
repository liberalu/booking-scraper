<?php

declare(strict_types=1);

namespace App\Services\Runs;

use App\DTO\ReadModel\RunLive;
use App\DTO\ReadModel\RunRate;
use App\DTO\Request\RunQueryInput;
use App\Enums\RunHealth;
use App\Enums\RunStatus;
use App\Enums\UrlItemStatus;
use App\Models\ScrapeRun;
use App\Models\ScrapeUrlItem;
use App\Repositories\RunDetailReadRepository;
use App\Repositories\RunLiveReadRepository;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;

final readonly class RunLiveService
{
    private const int DEAD_HEARTBEAT_S = 30;
    private const int HUNG_REQUEST_S = 30;
    private const int RATE_WINDOW_S = 60;
    private const int IN_FLIGHT_LIMIT = 50;
    private const int ACTIVITY_LIMIT = 20;

    public function __construct(
        private RunLiveReadRepository $live,
        private RunDetailReadRepository $runs,
    ) {
    }

    public function show(RunQueryInput $input, ScrapeRun $run): RunLive
    {
        $now = Date::now('UTC');
        $inFlight = $this->live->inFlight($run, self::IN_FLIGHT_LIMIT);
        $rate = $this->rate($run, $now);

        return new RunLive(
            run: $run,
            now: $now,
            health: $this->health($run, $inFlight, $now),
            inFlight: $inFlight,
            rate: $rate,
            etaMinutes: $this->etaMinutes($run, $rate),
            failureGroups: $this->live->failureGroups($run, $input->includeAcknowledged),
            includesAcknowledged: $input->includeAcknowledged,
            recentActivity: $this->live->recentActivity($run, self::ACTIVITY_LIMIT),
            events: $this->runs->events($run),
        );
    }

    /**
     * @param  list<ScrapeUrlItem>  $inFlight
     */
    private function health(ScrapeRun $run, array $inFlight, CarbonInterface $now): ?RunHealth
    {
        if ($run->status !== RunStatus::Running->value) {
            return null;
        }
        $lastActivity = $run->last_heartbeat ?? $run->started_at;
        if ($lastActivity === null || $lastActivity->diffInSeconds($now, true) > self::DEAD_HEARTBEAT_S) {
            return RunHealth::Dead;
        }
        $isHung = static fn (ScrapeUrlItem $item): bool => $item->claimed_at !== null
            && $item->claimed_at->diffInSeconds($now, true) > self::HUNG_REQUEST_S;

        return array_any($inFlight, $isHung) ? RunHealth::Stuck : RunHealth::Healthy;
    }

    private function rate(ScrapeRun $run, CarbonInterface $now): RunRate
    {
        $since = $now->copy()->subSeconds(self::RATE_WINDOW_S);

        return new RunRate(
            windowSeconds: self::RATE_WINDOW_S,
            done: $this->live->countFinishedSince($run, UrlItemStatus::Done, $since),
            failed: $this->live->countFinishedSince($run, UrlItemStatus::Failed, $since),
        );
    }

    private function etaMinutes(ScrapeRun $run, RunRate $rate): ?int
    {
        if ($run->status !== RunStatus::Running->value || $rate->done === 0) {
            return null;
        }
        $pending = $this->runs->pendingCount($run);

        return $pending === 0 ? 0 : max(1, (int) round($pending / $rate->donePerMinute()));
    }
}
