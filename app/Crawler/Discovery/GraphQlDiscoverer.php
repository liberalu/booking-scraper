<?php

declare(strict_types=1);

namespace App\Crawler\Discovery;

use App\Crawler\CrawlerContext;
use App\Discovery\GraphQlUrls;
use App\Issues\CrawlerIssueType;
use App\Parsers\PricedByListing;
use App\Runs\RunEvent;
use App\Runs\RunFailsafe;
use Generator;
use RoachPHP\Http\Request;
use RoachPHP\Http\Response;
use RoachPHP\Spider\ParseResult;
use Throwable;

/**
 * Magento's product search. A page the backend cannot answer is asked for again in smaller pieces.
 */
final class GraphQlDiscoverer implements Discoverer
{
    private const int DEFAULT_PAGE_SIZE = 50;
    private const string OUTCOME_SUBDIVIDED = 'subdivided';
    private const string OUTCOME_GAVE_UP = 'micro_range_failed';

    private readonly ListingPage $listing;
    private readonly int $pageSize;
    private bool $everyPageRequested = false;

    public function __construct(
        private readonly DiscoverOptions $options,
        private readonly CrawlerContext $crawler,
    ) {
        $this->listing = new ListingPage(
            $options,
            $crawler,
            isPriceTrusted: !is_a($options->parser(), PricedByListing::class, true),
        );
        $this->pageSize = max(1, $options->pageSize ?? self::DEFAULT_PAGE_SIZE);
    }

    public function seedRequest(string $url): Request
    {
        return $this->request($url, 1);
    }

    public function parse(Response $response): Generator
    {
        if ($response->getStatus() >= 500 && $response->getStatus() < 600) {
            yield from $this->subdivide($response);

            return;
        }

        $listing = $this->options->parser()::parseCategoryPage($response->getBody());
        if ($listing->products === []) {
            $this->listing->reportEmpty($response);

            return;
        }

        yield from $this->listing->emit($listing->products);

        if ($this->everyPageRequested) {
            return;
        }
        if ($listing->total > 0) {
            $this->everyPageRequested = true;
            $lastPage = $this->options->lastPage($listing->total, $this->pageSize);
            for ($page = 2; $page <= $lastPage; $page++) {
                yield $this->page($page);
            }

            return;
        }

        $depth = GraphQlUrls::parsePageUrl($response->getRequest()->getUri())['subdivision_depth'];
        $next = ListingPage::number($response) + 1;
        if ($listing->total === null && $depth === 0 && $this->options->allowsPage($next)) {
            yield $this->page($next);
        }
    }

    /**
     * @return Generator<mixed, ParseResult, mixed, mixed>
     */
    private function subdivide(Response $response): Generator
    {
        $url = $response->getRequest()->getUri();
        $status = $response->getStatus();
        ['page' => $page, 'page_size' => $pageSize, 'subdivision_depth' => $depth] = GraphQlUrls::parsePageUrl($url);
        $page = $page !== 0 ? $page : ListingPage::number($response);
        $pageSize = $pageSize !== 0 ? $pageSize : $this->pageSize;

        $this->crawler->issues()->add(
            CrawlerIssueType::DiscoverBackend5xx,
            'url',
            $url,
            sprintf('HTTP %d on page %d (size %d, depth %d)', $status, $page, $pageSize, $depth),
        );

        if ($depth >= 1) {
            fwrite(STDERR, sprintf(
                "  subdivided page %d (size %d) failed again — leaving it for the next run\n",
                $page,
                $pageSize,
            ));
            $this->record(self::OUTCOME_GAVE_UP, $page, $pageSize, $depth, $status, 0, null);

            return;
        }

        $subSize = max($this->options->subdivideMinPageSize, intdiv($pageSize, $this->options->subdivideFactor));
        $ratio = max(1, intdiv($pageSize, $subSize));
        $firstSub = ($page - 1) * $ratio + 1;

        printf("  subdividing page %d (size %d) into %d × pageSize=%d\n", $page, $pageSize, $ratio, $subSize);
        for ($i = 0; $i < $ratio; $i++) {
            yield $this->page($firstSub + $i, $subSize, 1);
        }
        $this->record(self::OUTCOME_SUBDIVIDED, $page, $pageSize, $depth, $status, $ratio, $subSize);

        // A failed first page asks for nothing more: its pieces will tell the total.
        if (!$this->everyPageRequested && $page !== 1 && $this->options->allowsPage($page + 1)) {
            yield $this->page($page + 1);
        }
    }

    private function record(
        string $outcome,
        int $page,
        int $pageSize,
        int $depth,
        int $httpStatus,
        int $subCount,
        ?int $subSize,
    ): void {
        if ($this->options->runId === null) {
            return;
        }

        try {
            (new RunFailsafe())->recordEvent($this->options->runId, RunEvent::SUBDIVIDED, [
                'outcome' => $outcome,
                'page' => $page,
                'page_size' => $pageSize,
                'depth' => $depth,
                'http_status' => $httpStatus,
                'sub_count' => $subCount,
                'sub_size' => $subSize,
            ]);
        } catch (Throwable $throwable) {
            fwrite(STDERR, "  could not record subdivision event: {$throwable->getMessage()}\n");
        }
    }

    private function page(int $page, ?int $pageSize = null, int $depth = 0): ParseResult
    {
        $url = GraphQlUrls::buildPageUrl(
            $this->options->baseUrl,
            $this->options->categoryIds,
            $pageSize ?? $this->pageSize,
            $page,
            $depth,
        );

        return ParseResult::fromValue($this->request($url, $page));
    }

    private function request(string $url, int $page): Request
    {
        return new Request('GET', $url, $this->parse(...), [
            ListingPage::NUMBER_OPTION => $page,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);
    }
}
