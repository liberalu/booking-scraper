<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Discovery\UrlType;
use App\Issues\LifecycleState;
use App\Models\DiscoveredUrl;
use App\Support\UrlUtils;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final class DiscoveredUrlRepository
{
    public function upsert(
        int $shopId,
        string $url,
        string $source,
        ?int $runId = null,
    ): DiscoveredUrl {
        $normalized = UrlUtils::normalize($url);
        $now = Date::now('UTC');

        $sets = ['last_seen_at = ?'];
        $bindings = [$now];

        if ($runId !== null) {
            $sets[] = 'last_seen_run_id = ?';
            $bindings[] = $runId;
        }

        $sql = sprintf(
            'insert into discovered_urls
                 (shop_id, url, normalized_url, source, url_type, fail_count,
                  first_seen_at, last_seen_at, last_seen_run_id)
             values (?, ?, ?, ?, ?, 0, ?, ?, ?)
             on conflict (shop_id, normalized_url) do update set %s
             returning id',
            implode(', ', $sets),
        );

        $row = DB::selectOne($sql, [
            $shopId, $url, $normalized, $source, UrlType::Unknown->value,
            $now, $now, $runId,
            ...$bindings,
        ]);

        return DiscoveredUrl::findOrFail(DatabaseRow::from($row)->int('id'));
    }

    public function find(int $shopId, string $url): ?DiscoveredUrl
    {
        return DiscoveredUrl::where('shop_id', $shopId)
            ->where('normalized_url', UrlUtils::normalize($url))
            ->first();
    }

    public function save(DiscoveredUrl $row): void
    {
        $row->save();
    }

    /**
     * Why the page was judged not to be a book.
     *
     * @param list<array{key: string, points: int}> $reasons
     */
    public function saveRejection(DiscoveredUrl $row, int $bookScore, array $reasons): void
    {
        DB::table('url_classifications')->updateOrInsert(
            [
                'discovered_url_id' => $row->id,
            ],
            [
                'book_score' => $bookScore,
                'is_book_product' => false,
                'reasons' => json_encode($reasons),
                'classified_at' => Date::now('UTC'),
            ],
        );
    }

    /**
     * Open scrape_failures for a URL the crawler has since decided about — it
     * either persisted it or is unreachable — are history, not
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
}
