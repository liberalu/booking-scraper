<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Repositories\CanonicalBookRepository;
use App\Repositories\CrawlerQueueRepository;
use App\Repositories\DiscoveredUrlRepository;
use App\Runs\FailureReason;
use App\Runs\ProgressReporter;
use App\Support\Config;
use App\Support\ParserRegistry;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

final readonly class SerialScanner
{
    public function __construct(
        private string $shop,
        private Config $config,
        private Persister $persister,
        private int $shopId,
        private ?int $runId,
        private ?Watchdog $watchdog = null,
        private CanonicalBookRepository $canonical = new CanonicalBookRepository(),
        private ProgressReporter $progress = new ProgressReporter(),
        private CrawlerQueueRepository $queue = new CrawlerQueueRepository(),
        private DiscoveredUrlRepository $urls = new DiscoveredUrlRepository(),
        private IssueBuffer $issues = new IssueBuffer(),
        private ?FlareSolverr $flareSolverr = null,
    ) {
    }

    /**
     * @param  iterable<string>  $urls
     * @return array{added: int, updated: int, canonical: int, non_product: int, failed: int}
     */
    public function run(iterable $urls): array
    {
        $fsConfig = $this->config->flaresolverr();
        if ($fsConfig === null) {
            throw new RuntimeException("shop {$this->shop} has no [flaresolverr] block");
        }

        $flareSolverr = $this->flareSolverr ?? new FlareSolverr(
            $fsConfig['endpoint'],
            $fsConfig['max_timeout_ms'],
            $fsConfig['session_ttl_minutes'],
        );

        $parser = ParserRegistry::for($this->shop);
        $tally = [
            'added' => 0,
            'updated' => 0,
            'canonical' => 0,
            'non_product' => 0,
            'failed' => 0,
        ];
        $delaySeconds = $this->config->downloadDelay();
        if ($this->shop === 'almalittera') {
            $delaySeconds = max($delaySeconds, 3.0);
        }
        $delayMicroseconds = (int) ($delaySeconds * 1_000_000);
        $first = true;

        try {
            foreach ($urls as $url) {
                if (!$first && $delayMicroseconds > 0) {
                    Sleep::usleep($delayMicroseconds);
                }
                $first = false;

                $this->progress->tick($tally);
                $this->claim($url);

                try {
                    $response = $flareSolverr->get($url);
                } catch (Throwable $e) {
                    $tally['failed']++;

                    $this->watchdog?->recordActivity();
                    fwrite(STDERR, sprintf("  fetch failed  %s  %s\n", $url, $e->getMessage()));
                    $this->markFetchFailed($url, null, $e->getMessage());

                    continue;
                }

                $this->watchdog?->recordActivity();

                if ($this->shop === 'almalittera' && ($response['status'] === 429 || trim($response['body']) === 'local_rate_limited')) {
                    $this->markFetchFailed($url, 429);

                    throw new RuntimeException('HTTP 429 from Alma littera; scan stopped with the remaining queue intact', 429);
                }

                if ($response['status'] !== 200) {
                    $tally['failed']++;
                    fwrite(STDERR, sprintf("  HTTP %d  %s\n", $response['status'], $url));
                    $this->markFetchFailed($url, $response['status']);

                    continue;
                }

                $this->markDone($url, $response['status'], strlen($response['body']));
                $parsed = $parser::parseProductPage($response['body']);

                if (($parsed['is_book_product'] ?? false) !== true) {
                    $this->markNonProduct($url, $parsed);
                    $tally['non_product']++;

                    continue;
                }

                $title = $parsed['title'] ?? null;
                if (!is_string($title) || trim($title) === '') {
                    $this->issues->add('missing_title', 'title', $url, 'product page parsed without a title');
                    $tally['failed']++;

                    continue;
                }

                if (($parsed['_emit_as'] ?? null) === 'book') {
                    try {
                        $this->canonical->upsert($parsed + [
                            'source_url' => $url,
                        ]);
                        $tally['canonical']++;
                    } catch (Throwable $e) {
                        $tally['failed']++;
                        $this->markPersistFailed($url, $e->getMessage());
                    }

                    continue;
                }

                try {
                    ['result' => $result] = $this->persister->persist(
                        $this->shopId,
                        $url,
                        $parsed,
                        $this->runId,
                    );
                    $result->created ? $tally['added']++ : $tally['updated']++;
                } catch (Throwable $e) {
                    $tally['failed']++;
                    $this->markPersistFailed($url, $e->getMessage());
                }
            }
        } finally {

            $flareSolverr->close();
        }

        return $tally;
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private function markNonProduct(string $url, array $parsed): void
    {
        $score = $parsed['book_score'] ?? 0;
        $reasons = [];
        foreach (is_array($parsed['book_score_reasons'] ?? null) ? $parsed['book_score_reasons'] : [] as $reason) {
            if (is_array($reason) && is_string($reason['key'] ?? null) && is_int($reason['points'] ?? null)) {
                $reasons[] = [
                    'key' => $reason['key'],
                    'points' => $reason['points'],
                ];
            }
        }

        try {
            $this->urls->markNonProduct($this->shopId, $url, $this->runId, is_int($score) ? $score : 0, $reasons);
        } catch (Throwable $throwable) {
            fwrite(STDERR, sprintf("  classification failed  %s  %s\n", $url, $throwable->getMessage()));
        }
    }

    private function claim(string $url): void
    {
        if ($this->runId !== null) {
            $this->queue->claim($this->runId, [$url]);
        }
    }

    private function markDone(string $url, int $httpStatus, int $responseBytes): void
    {
        if ($this->runId !== null) {
            $this->queue->markDone($this->runId, $url, $httpStatus, $responseBytes);
        }
    }

    private function markFetchFailed(string $url, ?int $httpStatus = null, ?string $detail = null): void
    {
        if ($this->runId !== null) {
            $this->queue->markFailed($this->runId, $url, FailureReason::fetch($httpStatus), $httpStatus, $detail);
        }

        try {
            $this->urls->recordFetchFailure($this->shopId, $url, $httpStatus, $this->runId);
        } catch (Throwable $throwable) {
            fwrite(STDERR, sprintf("  failure count update failed  %s  %s\n", $url, $throwable->getMessage()));
        }
    }

    private function markPersistFailed(string $url, string $detail): void
    {
        fwrite(STDERR, sprintf("  persist failed  %s  %s\n", $url, $detail));
        if ($this->runId !== null) {
            $this->queue->markFailed($this->runId, $url, FailureReason::PERSIST_ERROR, detail: $detail);
        }
    }
}
