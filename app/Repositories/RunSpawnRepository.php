<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ReadModel\RunStateSnapshot;
use App\DTO\Request\RunMutationInput;
use App\Enums\RunPhase;
use App\Enums\RunStatus;
use App\Enums\UrlItemStatus;
use App\Models\ScrapeRun;
use App\Models\Shop;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final class RunSpawnRepository
{
    /**
     * Phases that fetch nothing from the shop, so a crawl may start beside them.
     */
    private const array OFFLINE_PHASES = [RunPhase::Validate->value, RunPhase::Match->value];

    public function shopByName(string $name): ?Shop
    {
        return Shop::where('name', $name)->first();
    }

    public function activeRunForShop(int $shopId): ?ScrapeRun
    {
        return ScrapeRun::where('shop_id', $shopId)
            ->whereIn('status', RunStatus::ACTIVE)
            ->whereNotIn('phase', self::OFFLINE_PHASES)
            ->orderBy('id')
            ->first();
    }

    public function pendingCount(ScrapeRun $run): int
    {
        return $run->urlItems()->where('status', UrlItemStatus::Pending->value)->count();
    }

    /**
     * Runs $operation in a transaction, on the run as it is once nobody else can change it.
     *
     * @template T
     *
     * @param  Closure(ScrapeRun): T  $operation
     * @return T
     */
    public function locked(ScrapeRun $run, Closure $operation): mixed
    {
        return DB::transaction(
            static fn (): mixed => $operation(ScrapeRun::whereKey($run->id)->lockForUpdate()->firstOrFail()),
        );
    }

    public function markResumable(ScrapeRun $run): void
    {
        ScrapeRun::whereKey($run->id)->update([
            'resumable_after_failure' => true,
        ]);
    }

    public function reopen(ScrapeRun $run): void
    {
        ScrapeRun::whereKey($run->id)->update([
            'status' => RunStatus::Running->value,
            'finished_at' => null,
            'close_reason' => null,
            'last_heartbeat' => Date::now('UTC'),
            'pid' => null,
        ]);
    }

    public function restore(ScrapeRun $run, RunStateSnapshot $snapshot): void
    {
        ScrapeRun::whereKey($run->id)->update($snapshot->toDatabaseValues());
    }

    public function hasRetryCandidates(RunMutationInput $input, ScrapeRun $run): bool
    {
        return $this->retryQuery($input, $run)->exists();
    }

    /**
     * Puts the failed URLs that match the filters back in the queue.
     *
     * @return int how many
     */
    public function requeueFailed(RunMutationInput $input, ScrapeRun $run): int
    {
        return DB::table('scrape_url_items')->whereIn('id', $this->retryQuery($input, $run)->select('sui.id'))->update([
            'status' => UrlItemStatus::Pending->value,
            'claimed_at' => null,
            'done_at' => null,
            'http_status' => null,
            'response_bytes' => null,
            'attempts' => 0,
        ]);
    }

    private function retryQuery(RunMutationInput $input, ScrapeRun $run): Builder
    {
        $filtered = $input->errorReasonIsNull || $input->errorReason !== ''
            || $input->httpStatusIsNull || $input->httpStatus !== null;
        $query = DB::table('scrape_url_items as sui')
            ->where('sui.run_id', $run->id)
            ->where('sui.status', UrlItemStatus::Failed->value);

        if (!$filtered) {
            return $query;
        }

        $latest = DB::table('scrape_failures')
            ->selectRaw(
                'scrape_url_item_id, error_reason, http_status,'
                . ' row_number() over (partition by scrape_url_item_id'
                . ' order by occurred_at desc, id desc) as rn',
            )
            ->where('run_id', $run->id);
        $query->joinSub($latest, 'lf', 'lf.scrape_url_item_id', '=', 'sui.id')
            ->where('lf.rn', 1);

        if ($input->errorReasonIsNull) {
            $query->whereNull('lf.error_reason');
        } elseif ($input->errorReason !== '') {
            $query->where('lf.error_reason', $input->errorReason);
        }
        if ($input->httpStatusIsNull) {
            $query->whereNull('lf.http_status');
        } elseif ($input->httpStatus !== null) {
            $query->where('lf.http_status', $input->httpStatus);
        }

        return $query;
    }
}
