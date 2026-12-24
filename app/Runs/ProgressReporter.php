<?php

declare(strict_types=1);

namespace App\Runs;

use App\Repositories\ProgressReporterRepository;
use Closure;

final class ProgressReporter
{
    private const int EVERY = 10;

    private ?int $runId = null;

    /**
     * @var (Closure(array<string, int>): int)|null
     */
    private ?Closure $processedFrom = null;

    /**
     * @var array<string, int>
     */
    private array $baseline = [];

    private int $ticks = 0;

    public function __construct(
        private readonly ProgressReporterRepository $repository = new ProgressReporterRepository(),
    ) {
    }

    /**
     * @param  callable(array<string, int>): int  $processedFrom
     * @param  array<string, int>  $baseline  what an adopted run already counted
     */
    public function bind(?int $runId, callable $processedFrom, array $baseline = []): void
    {
        $this->runId = $runId;
        $this->processedFrom = Closure::fromCallable($processedFrom);
        $this->baseline = $baseline;
        $this->ticks = 0;
    }

    public function reset(): void
    {
        $this->runId = null;
        $this->processedFrom = null;
        $this->baseline = [];
        $this->ticks = 0;
    }

    /**
     * @param array<string, int> $tally
     */
    public function tick(array $tally): void
    {
        $this->ticks++;
        if ($this->ticks % self::EVERY === 0) {
            $this->flush($tally);
        }
    }

    /**
     * @param array<string, int> $tally
     */
    public function flush(array $tally): void
    {
        if ($this->runId === null || !$this->processedFrom instanceof Closure) {
            return;
        }

        $this->repository->write(
            $this->runId,
            ($this->processedFrom)($tally) + ($this->baseline['processed'] ?? 0),
            [
                'added' => ($tally['added'] ?? 0) + ($this->baseline['added'] ?? 0),
                'updated' => ($tally['updated'] ?? 0) + ($this->baseline['updated'] ?? 0),
                'failed' => ($tally['failed'] ?? 0) + ($this->baseline['failed'] ?? 0),
            ],
        );
    }
}
