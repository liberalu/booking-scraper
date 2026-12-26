<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Crawler\RunLifecycle;
use App\Enums\RunStatus;
use App\Repositories\ShopRepository;
use App\Services\MatchService;
use App\Services\ValidateService;
use App\Support\Database;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Description('Run catalogue data-quality validation')]
#[Signature('books:validate
        {--shop=vaga}
        {--run-id=}
        {--match-first}
        {--database=}')]
final class ValidateBooks extends Command
{
    public function __construct(
        private readonly ValidateService $validation,
        private readonly MatchService $matching,
        private readonly ShopRepository $shops,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $database = $this->option('database');
        if (is_string($database) && $database !== '') {
            Database::boot($database);
        }

        $shopName = (string) $this->option('shop');
        $shop = $this->shops->byName($shopName);
        if ($this->option('match-first')) {
            $linked = $this->matching->isbnMatch($shopName);
            $this->line(sprintf('match step 1: %d shop_book(s) linked by ISBN', $linked));
        }

        $runIdOption = $this->option('run-id');
        $runId = is_string($runIdOption) && ctype_digit($runIdOption)
            ? (int) $runIdOption
            : null;
        $lifecycle = null;
        if ($runId === null) {
            $lifecycle = new RunLifecycle($shop->id, 'validate');
            $runId = $lifecycle->start()->id;
        }

        $this->line(sprintf('validate %s (run %d)', $shopName, $runId));

        try {
            $counters = $this->validation->run($shop->id, $runId);
        } catch (Throwable $throwable) {
            $lifecycle?->fail($throwable);
            $this->error($throwable->getMessage());

            return self::FAILURE;
        }

        $total = array_sum($counters);
        foreach ($counters as $key => $count) {
            $this->line(sprintf('  %-26s %6d', $key, $count));
        }
        $this->info(sprintf('total %d issue(s)', $total));
        $lifecycle?->progress(processed: $total, added: 0, updated: 0, errors: 0);
        $lifecycle?->finish(RunStatus::Completed->value);

        return self::SUCCESS;
    }
}
