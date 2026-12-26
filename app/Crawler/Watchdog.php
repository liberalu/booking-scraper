<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Contracts\RunLauncher;
use App\Enums\RunPhase;
use App\Enums\RunStatus;
use App\Repositories\WatchdogRepository;
use App\Runs\RunFailsafe;
use App\Runs\RunLaunchRequest;
use App\Support\CrawlSpawner;
use App\Support\SuspendDetector;
use Illuminate\Support\Sleep;
use Throwable;

final class Watchdog
{
    private const string RESTART_ROLE = 'stall-resume';
    private const float READINESS_TIMEOUT_S = 15.0;

    private ?int $childPid = null;
    private readonly string $markerPath;
    private bool $supervising = true;
    private bool $parentSuspended = false;

    public function __construct(
        private readonly int $runId,
        private readonly string $shop,
        private readonly string $phase,
        private readonly float $stallTimeout,
        private readonly float $heartbeatInterval = 5.0,
        private readonly int $maxResumeAttempts = 10,
        ?string $markerPath = null,
        private readonly ?string $dsn = null,
        private readonly RunFailsafe $failsafe = new RunFailsafe(),
        private readonly WatchdogRepository $runs = new WatchdogRepository(),
        private readonly string $strategy = '',
        private readonly RunLauncher $launcher = new CrawlSpawner(),
        private readonly ?int $cronJobId = null,
        private readonly int $maxPages = 0,
        private readonly int $maxBands = 0,
        private readonly int $resumedAttempt = 0,
        private readonly SuspendDetector $suspend = new SuspendDetector(),
    ) {
        $this->markerPath = $markerPath
            ?? sys_get_temp_dir() . "/book-scraper-activity-{$runId}-" . getmypid();
    }

    public function markerPath(): string
    {
        return $this->markerPath;
    }

    public function recordActivity(): void
    {

        @touch($this->markerPath);
    }

    public function start(): bool
    {
        if (!function_exists('pcntl_fork')) {
            fwrite(STDERR, "  watchdog: pcntl unavailable — running unsupervised\n");

            return false;
        }

        $this->recordActivity();

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($sockets === false) {
            fwrite(STDERR, "  watchdog: could not open a readiness channel — running unsupervised\n");

            return false;
        }
        [$parentEnd, $childEnd] = $sockets;

        $pid = pcntl_fork();
        if ($pid === -1) {
            fwrite(STDERR, "  watchdog: fork failed — running unsupervised\n");
            fclose($parentEnd);
            fclose($childEnd);

            return false;
        }
        if ($pid > 0) {
            fclose($childEnd);
            $ready = $this->awaitReadiness($parentEnd);
            fclose($parentEnd);
            if (!$ready) {
                pcntl_waitpid($pid, $status);
                fwrite(STDERR, "  watchdog: child did not report ready — running unsupervised\n");

                return false;
            }
            $this->childPid = $pid;

            return true;
        }

        fclose($parentEnd);
        $this->supervise(posix_getppid(), $childEnd);
        $this->exitWithoutDestructors();
    }

    public function stop(): void
    {
        if ($this->childPid === null) {
            @unlink($this->markerPath);

            return;
        }

        posix_kill($this->childPid, SIGTERM);
        pcntl_waitpid($this->childPid, $status);
        $this->childPid = null;
        @unlink($this->markerPath);
    }

    /**
     * @param resource $channel
     */
    private function awaitReadiness($channel): bool
    {
        stream_set_timeout($channel, (int) ceil(self::READINESS_TIMEOUT_S));
        $line = fgets($channel);

        return is_string($line) && trim($line) === 'ready';
    }

    private function exitWithoutDestructors(): never
    {
        posix_kill(posix_getpid(), SIGKILL);
        exit(0);
    }

    /**
     * @param resource $readiness
     */
    private function supervise(int $parentPid, $readiness): void
    {
        try {
            $this->runs->connect($this->dsn);
        } catch (Throwable $throwable) {
            fwrite(STDERR, "  watchdog: cannot connect ({$throwable->getMessage()})\n");
            fwrite($readiness, "failed\n");
            fclose($readiness);

            return;
        }
        fwrite($readiness, "ready\n");
        fclose($readiness);

        $this->supervising = true;
        pcntl_signal(SIGTERM, function (): void {
            $this->supervising = false;
        });

        $this->suspend->hasSlept();
        while ($this->supervising) {

            $this->interruptibleSleep($this->heartbeatInterval);
            pcntl_signal_dispatch();
            if (!$this->supervising) {
                break;
            }

            if (posix_kill($parentPid, 0) === false) {
                return;
            }

            $status = $this->tick();

            if ($status === RunStatus::Stopping->value) {
                fwrite(STDERR, "  watchdog: operator stop requested — signalling parent\n");
                $this->continueParent($parentPid);
                posix_kill($parentPid, SIGTERM);

                return;
            }

            if ($status === RunStatus::Paused->value) {
                if (!$this->parentSuspended) {
                    fwrite(STDERR, "  watchdog: operator pause requested — suspending parent\n");
                    posix_kill($parentPid, SIGSTOP);
                    $this->parentSuspended = true;
                }

                continue;
            }

            $this->continueParent($parentPid);

            if ($status !== null && !in_array($status, RunStatus::WORKING, true)) {
                return;
            }

            if ($this->suspend->hasSlept()) {
                // The crawl was asleep too, so its silence says nothing yet.
                fwrite(STDERR, "  watchdog: the machine slept — restarting the stall timer\n");
                $this->recordActivity();
            }

            if ($this->isStalled()) {
                $this->handleStall($parentPid);

                return;
            }
        }

        $this->continueParent($parentPid);
    }

    private function continueParent(int $parentPid): void
    {
        if (!$this->parentSuspended) {
            return;
        }

        posix_kill($parentPid, SIGCONT);
        $this->parentSuspended = false;
        $this->recordActivity();
    }

    private function tick(): ?string
    {
        try {
            return $this->runs->heartbeat($this->runId);
        } catch (Throwable $throwable) {

            fwrite(STDERR, "  watchdog: heartbeat failed ({$throwable->getMessage()})\n");
            $this->reconnect();

            return RunStatus::Running->value;
        }
    }

    /**
     * A restarted database drops this connection for good; the next tick tries again if it is still down.
     */
    private function reconnect(): void
    {
        try {
            $this->runs->connect($this->dsn);
        } catch (Throwable $throwable) {
            fwrite(STDERR, "  watchdog: cannot reconnect ({$throwable->getMessage()})\n");
        }
    }

    private function isStalled(): bool
    {
        clearstatcache(true, $this->markerPath);
        $mtime = @filemtime($this->markerPath);
        if ($mtime === false) {

            return false;
        }

        return (time() - $mtime) > $this->stallTimeout;
    }

    private function handleStall(int $parentPid): void
    {
        fwrite(STDERR, sprintf(
            "  watchdog: no activity for %.0fs — failing run %d and stopping the crawl\n",
            $this->stallTimeout,
            $this->runId,
        ));

        $this->failsafe->finalize($this->runId, RunStatus::Failed->value, 'stall_timeout', true, $this->dsn);

        posix_kill($parentPid, SIGTERM);

        $this->maybeRestart();
    }

    private function maybeRestart(): void
    {
        try {
            $this->runs->connect($this->dsn);
            // An adopted scan counts restarts on its one row; a restarted discover
            // is a new row each time, so its count travels with the process.
            $depth = max($this->runs->restartDepth($this->runId), $this->resumedAttempt);
            if ($depth >= $this->maxResumeAttempts) {
                fwrite(STDERR, sprintf(
                    "  watchdog: restart cap reached (%d/%d) — leaving run failed for an operator\n",
                    $depth,
                    $this->maxResumeAttempts,
                ));

                return;
            }

            $processed = $this->runs->processedCount($this->runId);
            $this->runs->recordRestart($this->runId, $depth + 1, $processed);

            $this->spawnReplacement($depth + 1);
        } catch (Throwable $throwable) {
            fwrite(STDERR, "  watchdog: restart bookkeeping failed ({$throwable->getMessage()})\n");
        }
    }

    private function spawnReplacement(int $attempt): void
    {
        $request = $this->phase === RunPhase::Scan->value
            ? new RunLaunchRequest(
                phase: RunPhase::Scan,
                shop: $this->shop,
                cronJobId: $this->cronJobId,
                role: self::RESTART_ROLE,
                adoptRunId: $this->runId,
            )
            : new RunLaunchRequest(
                phase: RunPhase::Discover,
                shop: $this->shop,
                strategy: $this->strategy,
                cronJobId: $this->cronJobId,
                role: self::RESTART_ROLE,
                maxPages: $this->maxPages,
                maxBands: $this->maxBands,
                resumedAttempt: $attempt,
            );

        $spawned = $this->launcher->spawnRequest($request);
        fwrite(STDERR, sprintf(
            "  watchdog: restarting — attempt %d, pid %s, log %s\n",
            $attempt,
            $spawned->pid ?? '?',
            $spawned->log,
        ));
    }

    private function interruptibleSleep(float $seconds): void
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            Sleep::usleep(200_000);
            pcntl_signal_dispatch();
        }
    }
}
