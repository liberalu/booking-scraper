<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Enums\RunStatus;
use App\Enums\ScanMode;
use App\Models\ScrapeRun;
use App\Repositories\CrawlerQueueRepository;
use App\Repositories\RunLifecycleRepository;
use App\Runs\RunReconciler;
use App\Runs\ScanLock;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

final class RunLifecycle
{
    private ?ScrapeRun $run = null;
    private bool $holdsLock = false;

    /**
     * What an adopted run had already done before this process took over.
     *
     * @var array{processed: int, added: int, updated: int, failed: int}
     */
    private array $baseline = [
        'processed' => 0,
        'added' => 0,
        'updated' => 0,
        'failed' => 0,
    ];

    public function __construct(
        private readonly int $shopId,
        private readonly string $phase,
        private readonly RunLifecycleRepository $runs = new RunLifecycleRepository(),
        private readonly ScanLock $scanLock = new ScanLock(),
        private readonly float $lockWaitSeconds = 0.0,
        private readonly ?int $cronJobId = null,
        private readonly ?ScanMode $covers = null,
    ) {
    }

    public function start(?int $urlsTotal = null): ScrapeRun
    {
        if (!$this->acquireLock()) {
            throw new RuntimeException(sprintf(
                'another process is already running %s for this shop — refusing to '
                . 'start a second one (two crawls would fetch the same URLs)',
                $this->phase,
            ));
        }
        $this->holdsLock = true;

        $run = $this->runs->start($this->shopId, $this->phase, $urlsTotal);
        $this->run = $run;
        $this->markCronJobRan();

        return $run;
    }

    public static function isCrawlPhase(string $phase): bool
    {
        return $phase === 'scan' || str_starts_with($phase, 'discover_');
    }

    public function id(): ?int
    {
        return $this->run?->id;
    }

    public function run(): ?ScrapeRun
    {
        return $this->run;
    }

    /**
     * @return array{processed: int, added: int, updated: int, failed: int}
     */
    public function baseline(): array
    {
        return $this->baseline;
    }

    public static function adopt(int $runId, float $lockWaitSeconds = 0.0, bool $retryRateLimited = false): self
    {
        $repository = new RunLifecycleRepository();
        $run = $repository->find($runId);
        $scanLock = new ScanLock();
        $reconciler = new RunReconciler();
        $shopId = $run->shop_id;
        $phase = $run->phase;
        $lifecycle = new self($shopId, $phase, $repository, $scanLock, $lockWaitSeconds);
        $lifecycle->run = $run;

        $lifecycle->baseline = [
            'processed' => new CrawlerQueueRepository()->doneCount($runId),
            'added' => $run->items_added,
            'updated' => $run->items_updated,
            'failed' => $run->error_count,
        ];

        if (!$lifecycle->acquireLock()) {
            throw new RuntimeException(
                'another process already owns this shop+phase — refusing to adopt',
            );
        }
        $lifecycle->holdsLock = true;

        $repository->adopt($runId);

        $released = $reconciler->releaseStuckProcessing($runId);
        $retried = $reconciler->resetRetryableFailures($runId, retryRateLimited: $retryRateLimited);
        if ($released > 0 || $retried > 0) {
            printf(
                "  inherited queue: %d released from processing, %d retryable failure(s) reset\n",
                $released,
                $retried,
            );
        }

        return $lifecycle;
    }

    public function progress(int $processed, int $added, int $updated, int $errors): void
    {
        if (!$this->run instanceof ScrapeRun) {
            return;
        }

        $this->runs->progress(
            $this->run->id,
            $this->baseline['processed'] + $processed,
            $this->baseline['added'] + $added,
            $this->baseline['updated'] + $updated,
            $this->baseline['failed'] + $errors,
        );
    }

    public function finish(string $status = RunStatus::Completed->value, ?string $closeReason = null): void
    {
        if ($this->run instanceof ScrapeRun) {
            $this->runs->finish($this->run->id, $status, $closeReason);
        }
        $this->releaseLock();
    }

    public function fail(Throwable $e): void
    {
        $this->finish(RunStatus::Failed->value, substr($e->getMessage(), 0, 500));
    }

    private function isPostPhase(): bool
    {
        return !self::isCrawlPhase($this->phase);
    }

    private function markCronJobRan(): void
    {
        [$phase, $strategy] = str_starts_with($this->phase, 'discover_')
            ? ['discover', substr($this->phase, strlen('discover_'))]
            : [$this->phase, null];

        if (!in_array($phase, ['scan', 'discover'], true)) {
            return;
        }

        try {
            $this->runs->stampCronJob($this->shopId, $phase, $strategy, $this->cronJobId, $this->covers);
        } catch (Throwable $throwable) {
            fwrite(STDERR, "  could not stamp cron last_run_at: {$throwable->getMessage()}\n");
        }
    }

    /**
     * A watchdog's replacement boots while the crawl it replaces is still exiting.
     */
    private function acquireLock(): bool
    {
        $deadline = microtime(true) + $this->lockWaitSeconds;
        while (!$this->scanLock->tryAcquireForSession($this->shopId, $this->isPostPhase())) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            Sleep::usleep(500_000);
        }

        return true;
    }

    private function releaseLock(): void
    {
        if ($this->holdsLock) {
            $this->scanLock->release($this->shopId, $this->isPostPhase());
            $this->holdsLock = false;
        }
    }
}
