<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Enums\CrawlCounter;
use App\Enums\CrawlerIssueType;
use GuzzleHttp\Exception\BadResponseException;
use ReflectionClass;
use RoachPHP\Http\ClientInterface;
use RoachPHP\Http\RequestException;

final readonly class RecordingClient implements ClientInterface
{
    public function __construct(
        private ClientInterface $inner,
        private IssueBuffer $issues = new IssueBuffer(),
        private ?CrawlerContext $context = null,
    ) {
    }

    public function pool(
        array $requests,
        ?callable $onFulfilled = null,
        ?callable $onRejected = null,
    ): void {
        $this->inner->pool(
            $requests,
            $onFulfilled,
            $onRejected ?? function (RequestException $exception): void {
                $request = $exception->getRequest();
                $detail = $this->detail($exception);
                $this->issues->add(
                    CrawlerIssueType::DiscoverFetchFailed,
                    'url',
                    $request->getUri(),
                    $detail,
                );
                if ($this->context instanceof CrawlerContext) {
                    $this->context->increment(CrawlCounter::Failed);
                    $this->context->markFetchFailed(
                        ScanSpider::queuedUrl($request),
                        $this->httpStatus($exception),
                        $detail,
                    );
                }
            },
        );
    }

    private function httpStatus(RequestException $exception): ?int
    {
        $previous = $exception->getPrevious();

        return $previous instanceof BadResponseException
            ? $previous->getResponse()->getStatusCode()
            : null;
    }

    private function detail(RequestException $exception): string
    {
        $previous = $exception->getPrevious();
        if ($previous instanceof BadResponseException) {
            return 'HTTP ' . $previous->getResponse()->getStatusCode();
        }
        $class = $previous ?? $exception;

        return new ReflectionClass($class)->getShortName();
    }
}
