<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Enums\CrawlCounter;
use App\Repositories\CrawlerQueueRepository;
use App\Repositories\DiscoveredUrlRepository;
use App\Runs\ProgressReporter;
use App\Services\Books\CanonicalBookUpsertService;
use App\Services\Crawler\DiscoveredUrlService;
use App\Support\FailureReason;
use Closure;
use Throwable;

/**
 * @phpstan-import-type Tally from CrawlerTypes
 */
final class CrawlerContext
{
    private ?Persister $persister = null;
    private readonly DiscoveredUrlRepository $urls;
    private readonly DiscoveredUrlService $verdicts;
    private readonly CanonicalBookUpsertService $canonical;
    private readonly CrawlerQueueRepository $queue;
    private ?ProgressReporter $progress = null;
    private int $shopId = 0;
    private ?int $runId = null;
    private ?Watchdog $watchdog = null;
    private int $filtered;

    /**
     * @var array<string, true>
     */
    private array $seen = [];

    /**
     * @var Tally
     */
    private array $tally;

    public function __construct(
        private readonly IssueBuffer $issues = new IssueBuffer(),
    ) {
        $this->urls = new DiscoveredUrlRepository();
        $this->verdicts = new DiscoveredUrlService($this->urls);
        $this->canonical = new CanonicalBookUpsertService();
        $this->queue = new CrawlerQueueRepository();
        $this->reset();
    }

    public function issues(): IssueBuffer
    {
        return $this->issues;
    }

    public function bind(
        Persister $persister,
        int $shopId,
        ?int $runId,
        ?ProgressReporter $progress = null,
    ): void {
        $this->persister = $persister;
        $this->progress = $progress;
        $this->shopId = $shopId;
        $this->runId = $runId;
        $this->reset();
    }

    public function reset(): void
    {
        $this->tally = [
            CrawlCounter::Added->value => 0,
            CrawlCounter::Updated->value => 0,
            CrawlCounter::Urls->value => 0,
            CrawlCounter::NonProduct->value => 0,
            CrawlCounter::Canonical->value => 0,
            CrawlCounter::Failed->value => 0,
        ];
        $this->filtered = 0;
        $this->seen = [];
        $this->issues->reset();
    }

    /**
     * @return Tally
     */
    public function tally(): array
    {
        return $this->tally;
    }

    public function increment(CrawlCounter $counter): void
    {
        $this->tally[$counter->value]++;
    }

    public function tick(): void
    {
        $this->progress?->tick($this->tally);
    }

    public function persister(): ?Persister
    {
        return $this->persister;
    }

    public function urls(): DiscoveredUrlRepository
    {
        return $this->urls;
    }

    public function verdicts(): DiscoveredUrlService
    {
        return $this->verdicts;
    }

    public function canonical(): CanonicalBookUpsertService
    {
        return $this->canonical;
    }

    public function shopId(): int
    {
        return $this->shopId;
    }

    public function runId(): ?int
    {
        return $this->runId;
    }

    /**
     * Claimed one request at a time: the reaper fails rows that stay claimed for two minutes.
     */
    public function markSending(string $url): void
    {
        $this->updateQueue($url, function (int $runId) use ($url): void {
            $this->queue->claim($runId, [$url]);
        });
    }

    public function markFetched(string $url, ?int $httpStatus = null, ?int $responseBytes = null): void
    {
        $this->updateQueue($url, function (int $runId) use ($url, $httpStatus, $responseBytes): void {
            $this->queue->markDone($runId, $url, $httpStatus, $responseBytes);
        });
    }

    /**
     * An HTTP error answer. Only 404/410 count towards delisting, through markUnreachable().
     */
    public function markRejected(string $url, int $httpStatus): void
    {
        $this->updateQueue($url, function (int $runId) use ($url, $httpStatus): void {
            $this->queue->markFailed($runId, $url, FailureReason::fetch($httpStatus), $httpStatus);
        });
    }

    /**
     * The request never produced a usable answer. It counts, but only a page that is gone delists the book.
     */
    public function markFetchFailed(string $url, ?int $httpStatus = null, ?string $detail = null): void
    {
        $this->updateQueue($url, function (int $runId) use ($url, $httpStatus, $detail): void {
            $this->queue->markFailed($runId, $url, FailureReason::fetch($httpStatus), $httpStatus, $detail);
            if ($this->shopId > 0) {
                $this->verdicts->recordFetchFailure($this->shopId, $url, $httpStatus, $runId);
            }
        });
    }

    public function markPersistFailed(string $url, string $detail): void
    {
        $this->updateQueue($url, function (int $runId) use ($url, $detail): void {
            $this->queue->markFailed($runId, $url, FailureReason::PERSIST_ERROR, detail: $detail);
        });
    }

    public function bindWatchdog(?Watchdog $watchdog): void
    {
        $this->watchdog = $watchdog;
    }

    public function recordActivity(): void
    {
        $this->watchdog?->recordActivity();
    }

    public function incrementFiltered(): void
    {
        $this->filtered++;
    }

    public function filteredCount(): int
    {
        return $this->filtered;
    }

    public function seenCount(): int
    {
        return count($this->seen);
    }

    public function remember(string $url): bool
    {
        if (isset($this->seen[$url])) {
            return false;
        }
        $this->seen[$url] = true;

        return true;
    }

    /**
     * @param Closure(int): void $update
     */
    private function updateQueue(string $url, Closure $update): void
    {
        if ($this->runId === null) {
            return;
        }

        try {
            $update($this->runId);
        } catch (Throwable $throwable) {
            fwrite(STDERR, sprintf("  queue update failed  %s  %s\n", $url, $throwable->getMessage()));
        }
    }
}
