<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ShopBook;
use App\Repositories\GoodsRepository;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Description('Delist the films, music, calendars and games stored as books')]
#[Signature('books:hide-goods
        {--apply : delist them; without it the command only lists them}')]
final class HideGoods extends Command
{
    public function __construct(
        private readonly GoodsRepository $goods,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $listings = $this->goods->active();
        foreach ($listings as $listing) {
            $this->line($this->row($listing));
        }
        $this->info(sprintf('%d listing(s) are goods', count($listings)));

        if (!$this->option('apply')) {
            $this->line('Nothing changed. Add --apply to delist them.');

            return self::SUCCESS;
        }

        $this->goods->hide($listings);
        $this->info('Delisted');

        return self::SUCCESS;
    }

    private function row(ShopBook $listing): string
    {
        return implode(' | ', [
            $listing->shop->name,
            $listing->title,
            $listing->isbn ?? '',
            implode(' > ', $listing->categories ?? []),
            $listing->url,
        ]);
    }
}
