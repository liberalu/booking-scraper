<?php

declare(strict_types=1);

namespace App\Services\Runs;

use App\DTO\ReadModel\RepeatedFailure;
use App\Enums\RunStatus;
use App\Models\ScrapeRun;
use App\Repositories\RepeatedFailureReadRepository;

final readonly class RepeatedFailureService
{
    /**
     * How many runs in a row must fail for the same reason.
     */
    private const int THRESHOLD = 3;

    public function __construct(
        private RepeatedFailureReadRepository $runs,
    ) {
    }

    /**
     * @return list<RepeatedFailure>
     */
    public function index(): array
    {
        $failures = [];
        foreach ($this->runs->finishedPhases() as $finished) {
            $recent = $this->runs->lastFinished($finished->shop_id, $finished->phase, self::THRESHOLD);
            if (count($recent) < self::THRESHOLD || !array_all($recent, $this->hasFailed(...))) {
                continue;
            }
            $reasons = $this->runs->failureReasons(array_map(static fn (ScrapeRun $run): int => $run->id, $recent));
            if (count($reasons) !== 1) {
                continue;
            }
            $failures[] = new RepeatedFailure(
                shop: $recent[0]->shop->name,
                phase: $finished->phase,
                count: self::THRESHOLD,
                errorReason: $reasons[0],
                latestRunId: $recent[0]->id,
            );
        }

        return $failures;
    }

    private function hasFailed(ScrapeRun $run): bool
    {
        return $run->status === RunStatus::Failed->value;
    }
}
