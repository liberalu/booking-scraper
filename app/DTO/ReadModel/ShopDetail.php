<?php

declare(strict_types=1);

namespace App\DTO\ReadModel;

use App\Models\Shop;
use App\Support\RunPresenter;

final readonly class ShopDetail
{
    /**
     * @param list<FieldCompleteness> $fields
     * @param list<RunSummary>        $recentRuns         newest first
     * @param array<string, string>   $rateSettings
     * @param list<string>            $discoverStrategies
     */
    public function __construct(
        public Shop $shop,
        public ShopStats $stats,
        public array $fields,
        public array $recentRuns,
        public array $rateSettings,
        public array $discoverStrategies,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $last = ($this->recentRuns[0] ?? null)?->run;

        return [
            'id' => $this->shop->id,
            'name' => $this->shop->name,
            'base_url' => $this->shop->base_url,
            'shop_books' => $this->stats->shopBooks,
            'active' => $this->stats->active,
            'discovered_urls' => $this->stats->discoveredUrls,
            'prices' => $this->stats->prices,
            'books' => $this->stats->shopBooks,
            'last_run_ago' => RunPresenter::relative($last?->started_at),
            'last_run_status' => RunPresenter::lastStatus($last),
            'field_stats' => [
                'total' => $this->stats->shopBooks,
                'fields' => $this->fieldStats(),
            ],
            'recent_runs' => array_map(static fn (RunSummary $run): array => $run->toArray(), $this->recentRuns),
            'rate_settings' => (object) $this->rateSettings,
            'discover_strategies' => $this->discoverStrategies,
        ];
    }

    /**
     * @return array<string, array{missing: int, present: int}>
     */
    private function fieldStats(): array
    {
        $stats = [];
        foreach ($this->fields as $field) {
            $stats[$field->field] = [
                'missing' => $field->missing(),
                'present' => $field->present,
            ];
        }

        return $stats;
    }
}
