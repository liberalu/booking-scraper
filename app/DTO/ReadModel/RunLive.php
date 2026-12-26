<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Enums\RunHealth;
use App\Models\ScrapeRun;
use App\Models\ScrapeRunEvent;
use App\Models\ScrapeUrlItem;
use App\Repositories\RunReconcilerRepository;
use App\Support\RunPresenter;
use Carbon\CarbonInterface;

final readonly class RunLive
{
    /**
     * @param list<ScrapeUrlItem>  $inFlight
     * @param list<FailureGroup>   $failureGroups
     * @param list<RunUrlItem>     $recentActivity
     * @param list<ScrapeRunEvent> $events
     */
    public function __construct(
        public ScrapeRun $run,
        public CarbonInterface $now,
        public ?RunHealth $health,
        public array $inFlight,
        public RunRate $rate,
        public ?int $etaMinutes,
        public array $failureGroups,
        public bool $includesAcknowledged,
        public array $recentActivity,
        public array $events,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'run_id' => $this->run->id,
            'status' => $this->run->status,
            'health' => $this->health->value ?? '',
            'last_heartbeat_age_s' => $this->age($this->run->last_heartbeat),
            'in_flight' => array_map($this->inFlightItem(...), $this->inFlight),
            'rate' => $this->rate->toArray(),
            'eta_min' => $this->etaMinutes,
            'failure_groups' => array_map(
                fn (FailureGroup $group): array => $group->toArray($this->includesAcknowledged),
                $this->failureGroups,
            ),
            'recent_activity' => array_map($this->activity(...), $this->recentActivity),
            'events' => array_map(RunPresenter::event(...), $this->events),
            'retry_cap' => RunReconcilerRepository::RETRY_CAP,
        ];
    }

    /**
     * @return array<string, float|int|string|null>
     */
    private function inFlightItem(ScrapeUrlItem $item): array
    {
        return [
            'url' => $item->url,
            'claimed_at' => RunPresenter::iso($item->claimed_at),
            'claimed_age_s' => $this->age($item->claimed_at),
            'request_delay_s' => $item->request_delay_s,
            'delay_source' => $item->delay_source,
            'retry_count' => $item->retry_count,
        ];
    }

    /**
     * @return array<string, float|int|string|null>
     */
    private function activity(RunUrlItem $activity): array
    {
        $item = $activity->item;
        $duration = $activity->durationSeconds();

        return [
            'url' => $item->url,
            'status' => $item->status,
            'http_status' => $item->http_status,
            'error_reason' => $activity->errorReason,
            'claimed_at' => RunPresenter::iso($item->claimed_at),
            'done_at' => RunPresenter::iso($item->done_at),
            'duration_s' => $duration === null ? null : round($duration, 6),
            'done_age_s' => $this->age($item->done_at),
            'request_delay_s' => $item->request_delay_s,
            'delay_source' => $item->delay_source,
            'response_bytes' => $item->response_bytes,
        ];
    }

    private function age(?CarbonInterface $since): ?float
    {
        return $since instanceof CarbonInterface ? round($since->diffInSeconds($this->now, true), 6) : null;
    }
}
