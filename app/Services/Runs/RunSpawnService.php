<?php

declare(strict_types=1);

namespace App\Services\Runs;

use App\Contracts\RunLauncher;
use App\DTO\ReadModel\RunStateSnapshot;
use App\DTO\Request\RunMutationInput;
use App\DTO\Result\RerunStarted;
use App\DTO\Result\RunContinued;
use App\DTO\Result\RunRetried;
use App\DTO\Result\RunStarted;
use App\Enums\RunPhase;
use App\Enums\RunStatus;
use App\Enums\ScanMode;
use App\Exceptions\ActionFailed;
use App\Models\ScrapeRun;
use App\Models\Shop;
use App\Repositories\RunSpawnRepository;
use App\Runs\RunLaunchRequest;
use App\Support\Config;
use Throwable;

final readonly class RunSpawnService
{
    public function __construct(
        private RunSpawnRepository $runs,
        private RunReservationService $reservations,
        private RunLauncher $launcher,
    ) {
    }

    public function store(RunMutationInput $input): RunStarted
    {
        $phase = RunPhase::tryFrom($input->phase);
        if ($phase === null) {
            throw ActionFailed::badRequest([
                'detail' => "Unknown phase: {$input->phase}",
            ]);
        }
        if ($input->strategy !== '' && $phase !== RunPhase::Discover) {
            throw ActionFailed::badRequest([
                'detail' => 'A discovery strategy only applies to discover runs',
            ]);
        }
        if ($input->urls !== '' && $input->mode !== ScanMode::Delta) {
            throw ActionFailed::badRequest([
                'detail' => 'Explicit URLs cannot be combined with a scan mode',
            ]);
        }

        $runPhase = $phase === RunPhase::Discover && $input->strategy !== ''
            ? RunPhase::DISCOVER_PREFIX . $input->strategy
            : $input->phase;
        $this->preflight($input->shop, $runPhase);
        $this->spawnRequest(new RunLaunchRequest(
            phase: $phase,
            shop: $input->shop,
            strategy: $input->strategy,
            mode: $input->mode,
            urls: $input->urls,
            cronJobId: $input->cronJobId,
        ));

        return new RunStarted($input->shop, $input->phase, $input->strategy, $input->mode);
    }

    public function rerun(ScrapeRun $run): RerunStarted
    {
        if (!in_array($run->status, RunStatus::FINISHED, true)) {
            throw ActionFailed::badRequest([
                'detail' => "Only terminal runs can be re-run; status='{$run->status}'",
            ]);
        }

        $shop = $run->shop->name;
        $this->preflight($shop, $run->phase);
        $adoptRunId = $this->reservations->reserveRerun($run);
        [$phase, $strategy] = RunPhase::split($run->phase);
        $this->spawn($phase, $shop, $strategy, adoptRunId: $adoptRunId);

        return new RerunStarted($run->id, $shop);
    }

    public function continueRun(ScrapeRun $run): RunContinued
    {
        $this->reservations->checkContinuable($run);
        $this->preflight($run->shop->name, $run->phase);
        $this->relaunch($run, $this->reservations->reserveContinue($run));

        return new RunContinued($run->id, $run->shop->name);
    }

    public function retry(RunMutationInput $input, ScrapeRun $run): RunRetried
    {
        $this->reservations->checkRetryable($input, $run);
        if (in_array($run->status, RunStatus::FINISHED, true)) {
            $this->preflight($run->shop->name, $run->phase);
        }

        $reservation = $this->reservations->reserveRetry($input, $run);
        $isReopened = $reservation->previous instanceof RunStateSnapshot;
        if ($isReopened) {
            $this->relaunch($run, $reservation->previous);
        }

        return new RunRetried($reservation->matches, $run->id, $isReopened ? RunStatus::Running->value : $reservation->status, $isReopened);
    }

    /**
     * Launches a crawl that adopts the reopened run, or puts the run back if none can start.
     */
    private function relaunch(ScrapeRun $run, RunStateSnapshot $previous): void
    {
        [$phase, $strategy] = RunPhase::split($run->phase);

        try {
            $this->spawn($phase, $run->shop->name, $strategy, adoptRunId: $run->id);
        } catch (ActionFailed $actionFailed) {
            $this->runs->restore($run, $previous);

            throw $actionFailed;
        }
    }

    private function preflight(string $shopName, string $phase): void
    {
        $shop = $this->runs->shopByName($shopName);
        if (!$shop instanceof Shop) {
            throw ActionFailed::notFound([
                'detail' => "Unknown shop: {$shopName}",
            ]);
        }

        try {
            $config = Config::forShop($shopName);
        } catch (Throwable) {
            throw ActionFailed::badRequest([
                'detail' => 'Shop configuration is invalid',
            ]);
        }

        [$basePhase, $strategy] = RunPhase::split($phase);
        if ($basePhase === RunPhase::Discover->value && ($strategy === '' || !$config->hasStrategy($strategy))) {
            throw ActionFailed::badRequest([
                'detail' => "Unknown discover strategy: {$strategy}",
            ]);
        }

        $existing = $this->runs->activeRunForShop($shop->id);
        if ($existing instanceof ScrapeRun) {
            throw ActionFailed::conflict([
                'detail' => "A {$existing->phase} run for {$shop->name} is already "
                    . "{$existing->status} (run #{$existing->id}).",
            ]);
        }
    }

    private function spawnRequest(RunLaunchRequest $request): void
    {
        try {
            $this->launcher->spawnRequest($request);
        } catch (Throwable $throwable) {
            throw ActionFailed::unavailable([
                'detail' => $throwable->getMessage(),
            ]);
        }
    }

    private function spawn(
        string $phase,
        string $shop,
        string $strategy = '',
        ?int $adoptRunId = null,
    ): void {
        try {
            $this->launcher->spawn($phase, $shop, $strategy, adoptRunId: $adoptRunId);
        } catch (Throwable $throwable) {
            throw ActionFailed::unavailable([
                'detail' => $throwable->getMessage(),
            ]);
        }
    }
}
