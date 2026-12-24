<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\UrlUtils;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final class CrawlerQueueRepository
{
    /** Half of the validator's stale_active horizon (ValidationRepository::STALE_CADENCE_DAYS × 2). */
    private const int STALE_SWEEP_DAYS = 14;

    public function discoveredUrlCount(int $shopId): int
    {
        return DB::table('discovered_urls')->where('shop_id', $shopId)->count();
    }

    /** @return list<string> */
    public function stableUrls(int $shopId): array
    {
        return $this->strings(DB::table('discovered_urls')
            ->where('shop_id', $shopId)
            ->whereIn('url_type', ['product', 'non_product', 'unreachable'])
            ->where('last_checked_at', '>=', Date::now('UTC')->subDays(7))
            ->pluck('normalized_url')
            ->all());
    }

    /**
     * Write a scan's whole queue up front, so whatever interrupts it leaves
     * behind exactly the URLs that are still to do.
     *
     * @param  iterable<list<string>>  $batches
     */
    public function enqueue(int $runId, int $shopId, iterable $batches): void
    {
        DB::transaction(static function () use ($runId, $shopId, $batches): void {
            $now = Date::now('UTC');
            foreach ($batches as $urls) {
                // By normalized_url: it is indexed and `url` is not. A 266k-URL queue
                // must not outlast the reaper, as nothing heartbeats until it is written.
                $discovered = DB::table('discovered_urls')
                    ->where('shop_id', $shopId)
                    ->whereIn('normalized_url', array_map(UrlUtils::normalize(...), $urls))
                    ->pluck('id', 'normalized_url');
                DB::table('scrape_url_items')->insertOrIgnore(array_map(
                    static fn (string $url): array => [
                        'run_id' => $runId,
                        'shop_id' => $shopId,
                        'discovered_url_id' => $discovered[UrlUtils::normalize($url)] ?? null,
                        'url' => $url,
                        'status' => 'pending',
                        'created_at' => $now,
                    ],
                    $urls,
                ));
            }
        });
    }

    public function settle(int $runId, string $url, bool $succeeded, ?int $httpStatus = null): void
    {
        DB::table('scrape_url_items')
            ->where('run_id', $runId)
            ->where('url', $url)
            ->increment('attempts', 1, [
                'status' => $succeeded ? 'done' : 'failed',
                'http_status' => $httpStatus,
                'done_at' => Date::now('UTC'),
            ]);
    }

    /**
     * A scan that reached its end has tried every URL; one still pending got no
     * verdict (5xx, transport error, untitled page). While the run is alive it
     * stays pending so a restart tries it again.
     */
    public function failUndecided(int $runId): int
    {
        return DB::table('scrape_url_items')
            ->where('run_id', $runId)
            ->where('status', 'pending')
            ->increment('attempts', 1, ['status' => 'failed', 'done_at' => Date::now('UTC')]);
    }

    public function doneCount(int $runId): int
    {
        return DB::table('scrape_url_items')
            ->where('run_id', $runId)
            ->where('status', 'done')
            ->count();
    }

    /** @return list<string> */
    public function pendingRunUrls(int $runId): array
    {
        return $this->strings(DB::table('scrape_url_items')
            ->where('run_id', $runId)
            ->where('status', 'pending')
            ->orderBy('id')
            ->pluck('url')
            ->all());
    }

    public function pendingRunUrlCount(int $runId, int $limit): int
    {
        return min(
            $limit,
            DB::table('scrape_url_items')
                ->where('run_id', $runId)
                ->where('status', 'pending')
                ->count(),
        );
    }

    /** @return Generator<int, list<string>, mixed, void> */
    public function pendingRunUrlBatches(int $runId, int $limit, int $batchSize = 500): Generator
    {
        $query = DB::table('scrape_url_items')
            ->where('run_id', $runId)
            ->where('status', 'pending')
            ->orderBy('id')
            ->limit($limit);

        yield from $this->batches($query->cursor(), $batchSize);
    }

    /** @return list<string> */
    public function scanUrls(int $shopId, string $mode, int $limit): array
    {
        return $this->strings($this->scanQuery($shopId, $mode)
            ->orderByRaw('last_checked_at asc nulls first')
            ->limit($limit)
            ->pluck('url')
            ->all());
    }

    public function scanUrlCount(int $shopId, string $mode, int $limit): int
    {
        return min($limit, $this->scanQuery($shopId, $mode)->count());
    }

    /** @return Generator<int, list<string>, mixed, void> */
    public function scanUrlBatches(
        int $shopId,
        string $mode,
        int $limit,
        int $batchSize = 500,
    ): Generator {
        $query = $this->scanQuery($shopId, $mode)
            ->orderByRaw('last_checked_at asc nulls first')
            ->orderBy('id')
            ->limit($limit);

        yield from $this->batches($query->cursor(), $batchSize);
    }

    private function scanQuery(int $shopId, string $mode): Builder
    {
        $query = DB::table('discovered_urls')
            ->where('shop_id', $shopId)
            ->where('url_type', '!=', 'non_product')
            ->where(static function (Builder $query): void {
                $query->where('fail_count', '<', 3)
                    ->orWhere('last_checked_at', '<', Date::now('UTC')->subDays(7))
                    ->orWhereNull('last_checked_at');
            });

        if ($mode === 'delta') {
            // Not-yet-products, plus a sweep of active books nobody has seen
            // for a fortnight: a product page that stopped persisting or
            // vanished would otherwise never be visited again until the
            // twice-monthly full rescan — which pegasas does not even have.
            $query->where(static function (Builder $query): void {
                $query->where('url_type', '!=', 'product')
                    ->orWhereExists(static function (Builder $sub): void {
                        $sub->selectRaw('1')
                            ->from('shop_books')
                            ->whereColumn('shop_books.id', 'discovered_urls.shop_book_id')
                            ->where('shop_books.is_active', true)
                            ->where('shop_books.last_seen_at', '<', Date::now('UTC')->subDays(self::STALE_SWEEP_DAYS));
                    });
            });
        }

        return $query;
    }

    /**
     * @param  iterable<mixed>  $rows
     * @return Generator<int, list<string>, mixed, void>
     */
    private function batches(iterable $rows, int $batchSize): Generator
    {
        $batch = [];
        foreach ($rows as $row) {
            $url = DatabaseRow::from($row)->nullableString('url');
            if ($url === null) {
                continue;
            }
            $batch[] = $url;
            if (count($batch) === $batchSize) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private function strings(array $values): array
    {
        return array_values(array_filter($values, is_string(...)));
    }
}
