<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Crawler\Scheduling\SubSecondClock;
use App\Crawler\Scheduling\SubSecondRequestScheduler;
use App\Repositories\CrawlerRetryRepository;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use InvalidArgumentException;
use League\Container\Container as LeagueContainer;
use League\Container\ReflectionContainer;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use RoachPHP\Core\Engine;
use RoachPHP\Core\EngineInterface;
use RoachPHP\Core\Runner;
use RoachPHP\Core\RunnerInterface;
use RoachPHP\Http\Client as RoachClient;
use RoachPHP\Http\ClientInterface;
use RoachPHP\ItemPipeline\ItemPipeline;
use RoachPHP\ItemPipeline\ItemPipelineInterface;
use RoachPHP\Scheduling\RequestSchedulerInterface;
use RoachPHP\Scheduling\Timing\ClockInterface;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Throwable;

final readonly class RoachContainer implements ContainerInterface
{
    private const string HTTP_DATE = 'D, d M Y H:i:s \G\M\T';

    private LeagueContainer $container;
    private SubSecondRequestScheduler $scheduler;

    /**
     * @param array<string, string> $almalitteraSignature
     */
    public function __construct(
        private float $requestDelaySeconds,
        private float $requestTimeout,
        private float $connectTimeout,
        private string $userAgent,
        private ?int $runId = null,
        private CrawlerRetryRepository $retries = new CrawlerRetryRepository(),
        private CrawlerContext $crawler = new CrawlerContext(),
        private array $almalitteraSignature = [],
    ) {
        $this->container = new LeagueContainer()->delegate(new ReflectionContainer());
        $this->scheduler = new SubSecondRequestScheduler(new SubSecondClock());
        $this->scheduler->setDelaySeconds($this->requestDelaySeconds);

        $this->registerBindings();
    }

    public function get(string $id): mixed
    {
        return $this->container->get($id);
    }

    public function has(string $id): bool
    {
        return $this->container->has($id);
    }

    public function scheduler(): SubSecondRequestScheduler
    {
        return $this->scheduler;
    }

    public function httpClient(bool $retryRateLimits = true): GuzzleClient
    {
        $stack = HandlerStack::create();
        $stack->push(Middleware::retry(
            function (
                int $retries,
                RequestInterface $request,
                ?ResponseInterface $response,
                ?Throwable $exception,
            ) use ($retryRateLimits): bool {
                $retry = $retries < 2 && (
                    $exception instanceof ConnectException
                    || ($retryRateLimits && $response?->getStatusCode() === 429)
                    || ($response instanceof ResponseInterface && $response->getStatusCode() >= 500)
                );
                if ($retry && $this->runId !== null) {
                    $this->retries->record(
                        $this->runId,
                        (string) $request->getUri(),
                        $retries + 1,
                        $response?->getStatusCode(),
                        $exception?->getMessage(),
                    );
                }

                return $retry;
            },
            $this->retryDelay(...),
        ));

        if ($this->almalitteraSignature !== []) {
            $stack->push(Middleware::mapRequest(function (RequestInterface $request): RequestInterface {
                $uri = $request->getUri();
                if ($uri->getScheme() !== 'https' || $uri->getAuthority() !== 'almalittera.lt') {
                    throw new InvalidArgumentException('Shopify Web Bot Auth requires the exact Alma littera HTTPS origin');
                }
                foreach ($this->almalitteraSignature as $name => $value) {
                    $request = $request->withHeader($name, $value);
                }

                return $request;
            }));
        }

        return new GuzzleClient([
            'handler' => $stack,
            'allow_redirects' => $this->almalitteraSignature === [],
            'timeout' => $this->requestTimeout,
            'connect_timeout' => $this->connectTimeout,
            'headers' => [
                'User-Agent' => $this->userAgent,
            ],
        ]);
    }

    private function registerBindings(): void
    {
        $this->container->addShared(ContainerInterface::class, $this->container);
        $this->container->addShared(CrawlerContext::class, $this->crawler);
        $this->container->addShared(IssueBuffer::class, $this->crawler->issues());

        $configuredLevel = getenv('CRAWLER_LOG_LEVEL');
        $level = $this->logLevel(is_string($configuredLevel) ? $configuredLevel : 'warning');
        $this->container->addShared(
            LoggerInterface::class,
            static fn (): LoggerInterface => new Logger('book-scraper')
                ->pushHandler(new StreamHandler('php://stdout', $level)),
        );
        $this->container->addShared(EventDispatcher::class, EventDispatcher::class);
        $this->container->addShared(EventDispatcherInterface::class, EventDispatcher::class);

        $this->container->addShared(ClockInterface::class, fn (): ClockInterface => new SubSecondClock());
        $this->container->addShared(RequestSchedulerInterface::class, fn (): RequestSchedulerInterface => $this->scheduler);

        $this->container->addShared(
            ClientInterface::class,
            fn (): ClientInterface => new RecordingClient(
                new RoachClient($this->httpClient()),
                $this->crawler->issues(),
                $this->crawler,
            ),
        );

        $this->container->add(
            ItemPipelineInterface::class,
            fn (): ItemPipelineInterface => $this->itemPipeline(),
        );
        $this->container->add(
            EngineInterface::class,
            fn (): EngineInterface => $this->engine(),
        );
        $this->container->add(
            RunnerInterface::class,
            fn (): RunnerInterface => new Runner(
                $this->container,
                $this->engine(),
            ),
        );
    }

    private function retryDelay(int $retries, ?ResponseInterface $response): int
    {
        $backoff = 500 * (2 ** max(0, $retries - 1));
        $retryAfter = trim($response?->getHeaderLine('Retry-After') ?? '');
        if (ctype_digit($retryAfter)) {
            $seconds = min((int) $retryAfter, intdiv(PHP_INT_MAX, 1_000_000));

            return max($backoff, $seconds * 1000);
        }

        $date = DateTimeImmutable::createFromFormat(self::HTTP_DATE, $retryAfter, new DateTimeZone('GMT'));
        if ($date !== false && $date->format(self::HTTP_DATE) === $retryAfter) {
            return max($backoff, ($date->getTimestamp() - time()) * 1000);
        }

        return $backoff;
    }

    private function itemPipeline(): ItemPipelineInterface
    {
        $pipeline = $this->container->get(ItemPipeline::class);
        if (!$pipeline instanceof ItemPipelineInterface) {
            throw new RuntimeException('Roach item pipeline binding is invalid.');
        }

        return $pipeline;
    }

    private function engine(): EngineInterface
    {
        $engine = $this->container->get(Engine::class);
        if (!$engine instanceof EngineInterface) {
            throw new RuntimeException('Roach engine binding is invalid.');
        }

        return $engine;
    }

    private function logLevel(string $value): Level
    {
        return match (strtolower($value)) {
            'debug' => Level::Debug,
            'info' => Level::Info,
            'notice' => Level::Notice,
            'warning' => Level::Warning,
            'error' => Level::Error,
            'critical' => Level::Critical,
            'alert' => Level::Alert,
            'emergency' => Level::Emergency,
            default => Level::Warning,
        };
    }
}
