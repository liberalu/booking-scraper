<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Crawler\RunLifecycle;
use App\Enums\RunStatus;
use App\Repositories\CliRunRepository;
use App\Repositories\ShopRepository;
use App\Services\MatchService;
use App\Support\Database;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Description('Link shop books to canonical books and backfill authors')]
#[Signature('books:match
        {--shop=vaga}
        {--synthesis}
        {--run-id=}
        {--database=}')]
final class MatchBooks extends Command
{
    public function __construct(
        private readonly MatchService $matching,
        private readonly ShopRepository $shops,
        private readonly CliRunRepository $runs,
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
        $runIdOption = $this->option('run-id');
        $runId = is_string($runIdOption) && ctype_digit($runIdOption)
            ? (int) $runIdOption
            : null;
        $lifecycle = null;
        if ($runId === null) {
            $lifecycle = new RunLifecycle($shop->id, 'match');
            $runId = $lifecycle->start()->id;
        }

        $synthesis = $this->option('synthesis') ? true : null;
        $this->line(sprintf(
            'match %s (run %d)%s',
            $shopName,
            $runId,
            $synthesis === true ? ' with synthesis' : '',
        ));

        try {
            $result = $this->matching->run($shopName, $synthesis);
        } catch (Throwable $throwable) {
            $lifecycle?->fail($throwable);
            $this->error($throwable->getMessage());

            return self::FAILURE;
        }

        foreach ($result->toArray() as $key => $count) {
            $this->line(sprintf('  %-20s %6d', $key, $count));
        }
        $this->runs->setItemsUpdated($runId, $result->booksLinked);
        $lifecycle?->progress(
            processed: $result->booksLinked,
            added: $result->booksSynthesized,
            updated: $result->booksLinked,
            errors: 0,
        );
        $lifecycle?->finish(RunStatus::Completed->value);
        $this->info(sprintf(
            'done — %d linked, %d author link(s), %d synthesised',
            $result->booksLinked,
            $result->authorsLinked,
            $result->booksSynthesized,
        ));

        return self::SUCCESS;
    }
}
