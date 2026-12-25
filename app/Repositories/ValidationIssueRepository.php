<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Issues\LifecycleState;
use App\Support\UrlUtils;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;

final readonly class ValidationIssueRepository
{
    private const array OPEN_STATES = [LifecycleState::New->value, LifecycleState::Acknowledged->value, LifecycleState::Snoozed->value];

    public function __construct(
        private DatabaseManager $database,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $issues
     */
    public function upsert(array $issues, int $shopId, int $runId): void
    {
        $issues = $this->resolveEntityFks($issues, $shopId);

        $byShopBook = [];
        $byDiscoveredUrl = [];
        $byUrl = [];
        foreach ($issues as $issue) {
            // One statement may not touch a row twice, so a repeated issue keeps only its last value.
            $row = DatabaseRow::from($issue);
            $kind = [$row->nullableString('field'), $row->nullableString('issue')];
            $shopBookId = $row->nullableInt('shop_book_id');
            $discoveredUrlId = $row->nullableInt('discovered_url_id');
            if ($shopBookId !== null) {
                $byShopBook[serialize([$shopBookId, $kind])] = $issue;
            } elseif ($discoveredUrlId !== null) {
                $byDiscoveredUrl[serialize([$discoveredUrlId, $kind])] = $issue;
            } else {
                $byUrl[serialize([$row->nullableString('url'), $kind])] = $issue;
            }
        }

        $this->upsertBatch($byShopBook, $shopId, $runId, '(shop_book_id, field, issue) where shop_book_id is not null');
        $this->upsertBatch($byDiscoveredUrl, $shopId, $runId, '(discovered_url_id, field, issue) where discovered_url_id is not null');
        $this->upsertBatch($byUrl, $shopId, $runId, '(url, field, issue) where shop_book_id is null and discovered_url_id is null');
    }

    public function resolveGone(int $shopId, int $runId): int
    {
        return $this->connection()->table('validation_issues')
            ->where('shop_id', $shopId)
            ->where('last_seen_run_id', '!=', $runId)
            ->whereIn('lifecycle_state', self::OPEN_STATES)
            ->update([
                'lifecycle_state' => LifecycleState::Resolved->value,
                'resolved_at' => Date::now('UTC'),
            ]);
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     * @return list<array<string, mixed>>
     */
    private function resolveEntityFks(array $issues, int $shopId): array
    {
        $unlinked = array_filter(
            $issues,
            static fn (array $issue): bool => !isset($issue['shop_book_id']) && !isset($issue['discovered_url_id']),
        );
        $urls = array_map(
            static fn (array $issue): string => DatabaseRow::from($issue)->nullableString('url') ?? '',
            $unlinked,
        );

        $shopBookRows = $this->connection()->table('shop_books')
            ->where('shop_id', $shopId)
            ->whereIn('url', $urls)
            ->get(['id', 'url']);
        $shopBookByUrl = [];
        foreach ($shopBookRows as $raw) {
            $row = DatabaseRow::from($raw);
            $shopBookByUrl[$row->string('url')] = $row->int('id');
        }

        $discoveredRows = $this->connection()->table('discovered_urls')
            ->where('shop_id', $shopId)
            ->whereIn('normalized_url', array_map(UrlUtils::normalize(...), $urls))
            ->get(['id', 'normalized_url']);
        $discoveredByUrl = [];
        foreach ($discoveredRows as $raw) {
            $row = DatabaseRow::from($raw);
            $discoveredByUrl[$row->string('normalized_url')] = $row->int('id');
        }

        foreach ($urls as $index => $url) {
            if (isset($shopBookByUrl[$url])) {
                $issues[$index]['shop_book_id'] = $shopBookByUrl[$url];
            } else {
                $issues[$index]['discovered_url_id'] = $discoveredByUrl[UrlUtils::normalize($url)] ?? null;
            }
        }

        return $issues;
    }

    /**
     * @param array<string, array<string, mixed>> $batch
     */
    private function upsertBatch(array $batch, int $shopId, int $runId, string $conflictTarget): void
    {
        $now = Date::now('UTC');

        foreach (array_chunk($batch, 500) as $chunk) {
            $rows = [];
            $bindings = [];
            foreach ($chunk as $issue) {
                $issueRow = DatabaseRow::from($issue);
                $state = $issueRow->nullableString('initial_state') ?? LifecycleState::New->value;
                $rows[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)';
                $bindings[] = $shopId;
                $bindings[] = $runId;
                $bindings[] = $runId;
                $bindings[] = $issueRow->nullableString('url') ?? '';
                $bindings[] = $issueRow->nullableString('field') ?? '';
                $bindings[] = $issueRow->nullableString('issue') ?? '';
                $bindings[] = $issueRow->nullableString('raw_value');
                $bindings[] = $issueRow->nullableInt('shop_book_id');
                $bindings[] = $issueRow->nullableInt('discovered_url_id');
                $bindings[] = $state;
                $bindings[] = $state === LifecycleState::Acknowledged->value ? $now : null;
            }

            $this->connection()->statement(
                sprintf(
                    'insert into validation_issues
                         (shop_id, last_seen_run_id, first_seen_run_id, url, field,
                          issue, raw_value, shop_book_id, discovered_url_id,
                          lifecycle_state, acknowledged_at, run_count)
                     values %s
                     on conflict %s do update set
                         last_seen_run_id = excluded.last_seen_run_id,
                         run_count = validation_issues.run_count + 1,
                         raw_value = excluded.raw_value,
                         lifecycle_state = case
                             when validation_issues.lifecycle_state = \'resolved\'
                                 then excluded.lifecycle_state
                             when validation_issues.lifecycle_state = \'snoozed\'
                                  and validation_issues.snoozed_until <= now()
                                 then \'new\'
                             else validation_issues.lifecycle_state
                         end,
                         resolved_at = case
                             when validation_issues.lifecycle_state = \'resolved\'
                                 then null
                             else validation_issues.resolved_at
                         end,
                         acknowledged_at = case
                             when validation_issues.lifecycle_state = \'resolved\'
                                  and excluded.lifecycle_state = \'acknowledged\'
                                 then excluded.acknowledged_at
                             else validation_issues.acknowledged_at
                         end',
                    implode(', ', $rows),
                    $conflictTarget,
                ),
                $bindings,
            );
        }
    }

    private function connection(): ConnectionInterface
    {
        return $this->database->connection();
    }
}
