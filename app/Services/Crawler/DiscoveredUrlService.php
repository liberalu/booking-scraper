<?php

declare(strict_types=1);

namespace App\Services\Crawler;

use App\Discovery\UrlSource;
use App\Discovery\UrlType;
use App\Models\DiscoveredUrl;
use App\Repositories\DiscoveredUrlRepository;
use App\Repositories\ShopBookRepository;
use App\Support\UrlUtils;
use Illuminate\Support\Facades\Date;

/**
 * What each fetch of a URL proves about it, and when its book is delisted.
 */
final readonly class DiscoveredUrlService
{
    /**
     * How many misses in a row before a URL is unreachable and its book delisted.
     */
    private const int UNREACHABLE_AFTER = 3;

    private const int OK = 200;

    public function __construct(
        private DiscoveredUrlRepository $urls = new DiscoveredUrlRepository(),
        private ShopBookRepository $shopBooks = new ShopBookRepository(),
    ) {
    }

    public function linkToShopBook(
        int $shopId,
        string $url,
        int $shopBookId,
        ?int $runId = null,
        bool $isPartial = false,
        bool $isConfirmedBook = false,
    ): DiscoveredUrl {
        $row = $this->urls->find($shopId, $url);
        if ($row instanceof DiscoveredUrl) {
            $row->url_type = $this->typeOfLinked($row->url_type, $isPartial, $isConfirmedBook);
        } else {
            $row = new DiscoveredUrl([
                'shop_id' => $shopId,
                'url' => $url,
                'normalized_url' => UrlUtils::normalize($url),
                'source' => UrlSource::Category->value,
                'url_type' => $this->bookType($isPartial),
                'first_seen_at' => Date::now('UTC'),
            ]);
        }
        $row->shop_book_id = $shopBookId;
        $row->fail_count = 0;
        $this->markSeen($row, self::OK, $runId);
        $this->urls->save($row);
        $this->urls->resolveOpenFailures($shopId, $url);

        return $row;
    }

    /**
     * The URL's record was saved as a canonical book, which has no shop_book to
     * link. Without this the delta queue would offer the URL again on every scan.
     */
    public function markCanonical(int $shopId, string $url, ?int $runId = null): void
    {
        $row = $this->urls->find($shopId, $url);
        if ($row instanceof DiscoveredUrl) {
            $row->url_type = UrlType::Product->value;
            $row->fail_count = 0;
            $this->markSeen($row, self::OK, $runId);
            $this->urls->save($row);
        }
        $this->urls->resolveOpenFailures($shopId, $url);
    }

    /**
     * A product URL answered 404/410. Three in a row and the URL is
     * `unreachable` and the book it carried is delisted; a later 200 through
     * linkToShopBook() undoes both.
     */
    public function markUnreachable(int $shopId, string $url, int $httpStatus, ?int $runId = null): ?DiscoveredUrl
    {
        $row = $this->urls->find($shopId, $url);
        if (!$row instanceof DiscoveredUrl) {
            return null;
        }
        $this->recordMiss($row, $httpStatus, $runId);
        $this->urls->save($row);

        return $row;
    }

    /**
     * @param list<array{key: string, points: int}> $reasons
     */
    public function markNonProduct(
        int $shopId,
        string $url,
        ?int $runId = null,
        int $bookScore = 0,
        array $reasons = [],
    ): ?DiscoveredUrl {
        $row = $this->urls->find($shopId, $url);
        if (!$row instanceof DiscoveredUrl) {
            return null;
        }

        if ($row->url_type === UrlType::Product->value) {
            // A page that used to be a product and now is not: the shop replaced
            // or removed it (WooCommerce and Cloudflare both answer 200 with a
            // "nothing here" page). Count it like a 404 rather than flip the type.
            $this->recordMiss($row, self::OK, $runId);
        } else {
            $row->url_type = UrlType::NonProduct->value;
            $row->fail_count = 0;
            $this->markSeen($row, self::OK, $runId);
        }
        $this->urls->save($row);
        $this->urls->saveRejection($row, $bookScore, $reasons);

        return $row;
    }

    /**
     * The request failed, so unlike recordMiss() nobody saw the page: last_seen_at stays.
     *
     * Only a page that is gone delists its book. An outage or a block also counts,
     * so a URL that keeps failing is scanned less often, but it proves nothing about the book.
     */
    public function recordFetchFailure(
        int $shopId,
        string $url,
        ?int $httpStatus = null,
        ?int $runId = null,
    ): ?DiscoveredUrl {
        $row = $this->urls->find($shopId, $url);
        if (!$row instanceof DiscoveredUrl) {
            return null;
        }

        $isGone = in_array($httpStatus, DiscoveredUrl::GONE_STATUSES, true);
        $row->fail_count = $isGone ? $this->nextMiss($row) : $row->fail_count + 1;
        $this->markChecked($row, $httpStatus, $runId);

        if ($isGone
            && $row->fail_count >= self::UNREACHABLE_AFTER
            && !in_array($row->url_type, [UrlType::NonProduct->value, UrlType::Unreachable->value], true)) {
            $this->retire($row);
        }
        $this->urls->save($row);

        return $row;
    }

    /**
     * A listing alone does not undo the page's own "not a product" verdict:
     * toys share the book categories and would be revived on every discover.
     */
    private function typeOfLinked(string $current, bool $isPartial, bool $isConfirmedBook): string
    {
        $isReplaced = match ($current) {
            UrlType::Unknown->value, UrlType::Unreachable->value => true,
            UrlType::NonProduct->value => $isConfirmedBook || !$isPartial,
            UrlType::ProductPartial->value => !$isPartial,
            default => false,
        };

        return $isReplaced ? $this->bookType($isPartial) : $current;
    }

    private function bookType(bool $isPartial): string
    {
        return $isPartial ? UrlType::ProductPartial->value : UrlType::Product->value;
    }

    private function recordMiss(DiscoveredUrl $row, int $httpStatus, ?int $runId): void
    {
        $row->fail_count = $this->nextMiss($row);
        $this->markSeen($row, $httpStatus, $runId);
        if ($row->fail_count >= self::UNREACHABLE_AFTER) {
            $this->retire($row);
        }
    }

    /**
     * Transient failures share the counter, so a miss after one starts a new streak.
     */
    private function nextMiss(DiscoveredUrl $row): int
    {
        return in_array($row->last_http_status, [self::OK, ...DiscoveredUrl::GONE_STATUSES], true)
            ? $row->fail_count + 1
            : 1;
    }

    private function retire(DiscoveredUrl $row): void
    {
        $row->url_type = UrlType::Unreachable->value;
        if ($row->shop_book_id !== null) {
            $this->shopBooks->delist($row->shop_book_id);
        }
        $this->urls->resolveOpenFailures($row->shop_id, $row->url);
    }

    private function markSeen(DiscoveredUrl $row, int $httpStatus, ?int $runId): void
    {
        $this->markChecked($row, $httpStatus, $runId);
        $row->last_seen_at = Date::now('UTC');
    }

    /**
     * The scan queue's "checked in the last 7 days" rule and the failure ledger both key off this.
     */
    private function markChecked(DiscoveredUrl $row, ?int $httpStatus, ?int $runId): void
    {
        $row->last_http_status = $httpStatus;
        $row->last_checked_at = Date::now('UTC');
        if ($runId !== null) {
            $row->last_seen_run_id = $runId;
        }
    }
}
