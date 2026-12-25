<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Discovery\UrlSource;
use App\Discovery\UrlType;
use App\Issues\LifecycleState;
use App\Models\DiscoveredUrl;
use App\Models\ShopBook;
use App\Support\UrlUtils;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final class DiscoveredUrlRepository
{
    /**
     * How many misses in a row before a URL is unreachable and its book delisted.
     */
    private const int UNREACHABLE_AFTER = 3;

    public function upsert(
        int $shopId,
        string $url,
        string $source,
        ?int $runId = null,
        ?int $shopBookId = null,
    ): DiscoveredUrl {
        $normalized = UrlUtils::normalize($url);
        $now = Date::now('UTC');
        $initialType = $shopBookId !== null ? UrlType::Product->value : UrlType::Unknown->value;

        $sets = ['last_seen_at = ?'];
        $bindings = [$now];

        if ($runId !== null) {
            $sets[] = 'last_seen_run_id = ?';
            $bindings[] = $runId;
        }
        if ($shopBookId !== null) {
            $sets[] = 'shop_book_id = ?';
            $bindings[] = $shopBookId;

            $sets[] = 'url_type = coalesce('
                . "case when discovered_urls.url_type = 'unknown' then 'product' "
                . "else discovered_urls.url_type end, 'product')";
        }

        $sql = sprintf(
            'insert into discovered_urls
                 (shop_id, url, normalized_url, source, url_type, fail_count,
                  first_seen_at, last_seen_at, last_seen_run_id, shop_book_id)
             values (?, ?, ?, ?, ?, 0, ?, ?, ?, ?)
             on conflict (shop_id, normalized_url) do update set %s
             returning id',
            implode(', ', $sets),
        );

        $row = DB::selectOne($sql, [
            $shopId, $url, $normalized, $source, $initialType,
            $now, $now, $runId, $shopBookId,
            ...$bindings,
        ]);

        return DiscoveredUrl::findOrFail(DatabaseRow::from($row)->int('id'));
    }

    public function linkToShopBook(
        int $shopId,
        string $url,
        int $shopBookId,
        ?int $runId = null,
        bool $isPartial = false,
        bool $isConfirmedBook = false,
    ): DiscoveredUrl {
        $targetType = $isPartial ? UrlType::ProductPartial->value : UrlType::Product->value;
        $normalized = UrlUtils::normalize($url);
        $now = Date::now('UTC');

        $existing = DiscoveredUrl::where('shop_id', $shopId)
            ->where('normalized_url', $normalized)
            ->first();

        if ($existing !== null) {
            if ($existing->shop_book_id !== $shopBookId) {
                $existing->shop_book_id = $shopBookId;
            }
            // A listing alone does not undo the page's own "not a product" verdict:
            // toys share the book categories and would be revived on every discover.
            $isOverruled = $existing->url_type === UrlType::NonProduct->value && ($isConfirmedBook || !$isPartial);
            if ($isOverruled || in_array($existing->url_type, [UrlType::Unknown->value, UrlType::Unreachable->value], true)) {
                $existing->url_type = $targetType;
            } elseif ($existing->url_type === UrlType::ProductPartial->value && !$isPartial) {
                $existing->url_type = UrlType::Product->value;
            }
            $existing->fail_count = 0;
            $existing->last_seen_at = $now;
            // A successful fetch is a check; the scan queue's "checked in the
            // last 7 days" rule and the failure ledger both key off it.
            $existing->last_checked_at = $now;
            $existing->last_http_status = 200;
            if ($runId !== null) {
                $existing->last_seen_run_id = $runId;
            }
            $existing->save();
            $this->resolveOpenFailures($shopId, $url);

            return $existing;
        }

        $record = new DiscoveredUrl();
        $record->shop_id = $shopId;
        $record->url = $url;
        $record->normalized_url = $normalized;

        $record->source = UrlSource::Category->value;
        $record->url_type = $targetType;
        $record->first_seen_at = $now;
        $record->last_seen_at = $now;
        $record->last_checked_at = $now;
        $record->last_http_status = 200;
        $record->last_seen_run_id = $runId;
        $record->shop_book_id = $shopBookId;
        $record->save();
        $this->resolveOpenFailures($shopId, $url);

        return $record;
    }

    /**
     * The URL's record was saved as a canonical book, which has no shop_book to
     * link. Without this the delta queue would offer the URL again on every scan.
     */
    public function markCanonical(int $shopId, string $url, ?int $runId = null): void
    {
        $now = Date::now('UTC');
        DiscoveredUrl::where('shop_id', $shopId)
            ->where('normalized_url', UrlUtils::normalize($url))
            ->update([
                'url_type' => UrlType::Product->value,
                'fail_count' => 0,
                'last_http_status' => 200,
                'last_checked_at' => $now,
                'last_seen_at' => $now,
                ...($runId === null ? [] : [
                    'last_seen_run_id' => $runId,
                ]),
            ]);
        $this->resolveOpenFailures($shopId, $url);
    }

    /**
     * Open scrape_failures for a URL the crawler has since decided about — it
     * either persisted (linkToShopBook) or is unreachable — are history, not
     * work: 23k of them sat in the New tab from runs months finished.
     */
    public function resolveOpenFailures(int $shopId, string $url): int
    {
        return DB::table('scrape_failures')
            ->where('shop_id', $shopId)
            ->whereIn('url', [$url, UrlUtils::normalize($url)])
            ->where('lifecycle_state', LifecycleState::New->value)
            ->update([
                'lifecycle_state' => LifecycleState::Resolved->value,
            ]);
    }

    /**
     * A product URL answered 404/410. Three in a row and the URL is
     * `unreachable` and the book it carried is delisted; a later 200 through
     * linkToShopBook() undoes both.
     */
    public function markUnreachable(int $shopId, string $url, int $httpStatus, ?int $runId = null): ?DiscoveredUrl
    {
        $row = $this->find($shopId, $url);
        if (!$row instanceof DiscoveredUrl) {
            return null;
        }
        $this->recordMiss($row, $httpStatus, $runId);
        $row->save();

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
        $now = Date::now('UTC');
        $row = $this->find($shopId, $url);
        if (!$row instanceof DiscoveredUrl) {
            return null;
        }

        if ($row->url_type === UrlType::Product->value) {
            // A page that used to be a product and now is not: the shop replaced
            // or removed it (WooCommerce and Cloudflare both answer 200 with a
            // "nothing here" page). Count it like a 404 rather than flip the type.
            $this->recordMiss($row, 200, $runId);
        } else {
            $row->url_type = UrlType::NonProduct->value;
            $row->fail_count = 0;
            $row->last_checked_at = $now;
            $row->last_seen_at = $now;
            $row->last_http_status = 200;
            if ($runId !== null) {
                $row->last_seen_run_id = $runId;
            }
        }
        $row->save();

        DB::table('url_classifications')->updateOrInsert(
            [
                'discovered_url_id' => $row->id,
            ],
            [
                'book_score' => $bookScore,
                'is_book_product' => false,
                'reasons' => json_encode($reasons),
                'classified_at' => $now,
            ],
        );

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
        $now = Date::now('UTC');
        $row = $this->find($shopId, $url);
        if (!$row instanceof DiscoveredUrl) {
            return null;
        }

        $gone = in_array($httpStatus, DiscoveredUrl::GONE_STATUSES, true);
        $row->fail_count = $gone ? $this->nextMiss($row) : $row->fail_count + 1;
        $row->last_checked_at = $now;
        $row->last_http_status = $httpStatus;
        if ($runId !== null) {
            $row->last_seen_run_id = $runId;
        }

        if ($gone
            && $row->fail_count >= self::UNREACHABLE_AFTER
            && !in_array($row->url_type, [UrlType::NonProduct->value, UrlType::Unreachable->value], true)) {
            $this->retire($row);
        }
        $row->save();

        return $row;
    }

    /**
     * @param array<string, true> $activeUrls
     */
    public function deactivateMissing(int $shopId, array $activeUrls): int
    {
        $now = Date::now('UTC');
        $deactivated = 0;

        ShopBook::select(['id', 'url'])
            ->where('shop_id', $shopId)
            ->where('is_active', true)
            ->chunkById(1000, function ($books) use ($activeUrls, $now, &$deactivated): void {
                $stale = $books
                    ->reject(fn ($book): bool => isset($activeUrls[$book->url]))
                    ->pluck('id')
                    ->all();
                if ($stale !== []) {
                    ShopBook::whereIn('id', $stale)
                        ->update([
                            'is_active' => false,
                            'inactive_since' => $now,
                        ]);
                    $deactivated += count($stale);
                }
            });

        return $deactivated;
    }

    private function recordMiss(DiscoveredUrl $row, int $httpStatus, ?int $runId): void
    {
        $now = Date::now('UTC');
        $row->fail_count = $this->nextMiss($row);
        $row->last_http_status = $httpStatus;
        $row->last_checked_at = $now;
        $row->last_seen_at = $now;
        if ($runId !== null) {
            $row->last_seen_run_id = $runId;
        }
        if ($row->fail_count >= self::UNREACHABLE_AFTER) {
            $this->retire($row);
        }
    }

    /**
     * Transient failures share the counter, so a miss after one starts a new streak.
     */
    private function nextMiss(DiscoveredUrl $row): int
    {
        return in_array($row->last_http_status, [200, ...DiscoveredUrl::GONE_STATUSES], true)
            ? $row->fail_count + 1
            : 1;
    }

    private function retire(DiscoveredUrl $row): void
    {
        $row->url_type = UrlType::Unreachable->value;
        if ($row->shop_book_id !== null) {
            ShopBook::whereKey($row->shop_book_id)
                ->where('is_active', true)
                ->update([
                    'is_active' => false,
                    'inactive_since' => Date::now('UTC'),
                ]);
        }
        $this->resolveOpenFailures($row->shop_id, $row->url);
    }

    private function find(int $shopId, string $url): ?DiscoveredUrl
    {
        return DiscoveredUrl::where('shop_id', $shopId)
            ->where('normalized_url', UrlUtils::normalize($url))
            ->first();
    }
}
