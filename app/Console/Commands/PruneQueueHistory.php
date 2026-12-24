<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Repositories\QueueHistoryRepository;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;

#[Description('Delete the per-URL queue rows of old finished runs')]
#[Signature('runs:prune-queue
        {--days=90 : keep the queue of runs that finished within this many days}
        {--delete : delete the rows; without it the command only reports them}')]
final class PruneQueueHistory extends Command
{
    /**
     * A failed run stays resumable for a week and needs its queue until then.
     */
    private const int MIN_DAYS = 7;

    public function __construct(
        private readonly QueueHistoryRepository $history,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => self::MIN_DAYS,
            ],
        ]);
        if ($days === false) {
            $this->error(sprintf('--days must be a whole number, at least %d', self::MIN_DAYS));

            return self::INVALID;
        }

        $cutoff = Date::now('UTC')->subDays($days);
        $runIds = $this->history->finishedRunIds($cutoff);
        $this->info(sprintf(
            '%d run(s) finished before %s: %d queue row(s) and %d failure record(s)',
            count($runIds),
            $cutoff->toDateString(),
            $this->history->queueRowCount($runIds),
            $this->history->failureCount($runIds),
        ));
        if (!$this->option('delete')) {
            $this->line('Nothing deleted. Add --delete to delete them.');

            return self::SUCCESS;
        }

        $deleted = 0;
        foreach ($runIds as $runId) {
            $deleted += $this->history->deleteQueueRows($runId);
        }
        $this->info(sprintf('Deleted %d queue row(s)', $deleted));

        return self::SUCCESS;
    }
}
