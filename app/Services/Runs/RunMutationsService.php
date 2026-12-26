<?php

declare(strict_types=1);

namespace App\Services\Runs;

use App\DTO\Request\RunMutationInput;
use App\DTO\Result\AcknowledgedFailures;
use App\DTO\Result\RunState;
use App\Enums\RunStatus;
use App\Exceptions\ActionFailed;
use App\Models\ScrapeRun;
use App\Repositories\ScrapeRunRepository;

final readonly class RunMutationsService
{
    public function __construct(
        private ScrapeRunRepository $runs,
    ) {
    }

    public function stop(ScrapeRun $run): RunState
    {
        if (!in_array($run->status, RunStatus::WORKING, true)) {
            return new RunState($run->id, $run->status);
        }
        $this->runs->requestStop($run);

        return new RunState($run->id, RunStatus::Stopping->value);
    }

    public function pause(ScrapeRun $run): RunState
    {
        if ($run->status !== RunStatus::Running->value) {
            return new RunState($run->id, $run->status);
        }
        $this->runs->pause($run);

        return new RunState($run->id, RunStatus::Paused->value);
    }

    public function resume(ScrapeRun $run): RunState
    {
        if ($run->status !== RunStatus::Paused->value) {
            return new RunState($run->id, $run->status);
        }
        $this->runs->resume($run);

        return new RunState($run->id, RunStatus::Running->value);
    }

    public function ackFailures(RunMutationInput $input, ScrapeRun $run): AcknowledgedFailures
    {
        $matches = $this->runs->acknowledgeFailures(
            $run,
            $input->errorReason,
            $input->errorReasonIsNull,
            $input->httpStatus,
            $input->httpStatusIsNull,
            $input->note,
        );
        if ($matches === 0) {
            throw ActionFailed::badRequest([
                'detail' => 'No matching scrape_failures rows to acknowledge.',
            ]);
        }

        return new AcknowledgedFailures(
            count: $matches,
            runId: $run->id,
            errorReason: $input->errorReasonIsNull || $input->errorReason === '' ? null : $input->errorReason,
            httpStatus: $input->httpStatusIsNull ? null : $input->httpStatus,
        );
    }
}
