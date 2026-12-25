<?php

declare(strict_types=1);

namespace App\Repositories;

use App\DTO\ReadModel\Page;
use App\DTO\ReadModel\PriceChange;
use App\DTO\Request\PriceQueryInput;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final readonly class PriceReadRepository
{
    public function __construct(
        private ShopRepository $shops,
    ) {
    }

    /**
     * @return Page<PriceChange> the largest changes first
     */
    public function changes(PriceQueryInput $input): Page
    {
        $shopId = $this->shops->filterId($input->shop);
        $cutoff = Date::now('UTC')->subDays($input->days);
        $bindings = [
            'cutoff' => $cutoff,
        ];
        $shopFilter = '';
        if ($shopId !== null) {
            $shopFilter = 'and sb.shop_id = :shop_id';
            $bindings['shop_id'] = $shopId;
        }

        $cte = "
            with ranked as (
                select p.shop_book_id, p.price, p.scraped_at,
                       lag(p.price) over (
                           partition by p.shop_book_id order by p.scraped_at
                       ) as prev_price
                from prices p
                join shop_books sb on sb.id = p.shop_book_id
                where p.scraped_at >= :cutoff
                {$shopFilter}
            ),
            changes as (
                select r.shop_book_id, sb.title, s.name as shop, r.prev_price,
                       r.price as new_price,
                       r.price - r.prev_price as change,
                       r.scraped_at,
                       row_number() over (
                           partition by r.shop_book_id, r.prev_price, r.price
                           order by r.scraped_at desc
                       ) as rn
                from ranked r
                join shop_books sb on sb.id = r.shop_book_id
                join shops s on s.id = sb.shop_id
                where r.prev_price is not null and r.price != r.prev_price
            )
        ";

        $total = DatabaseRow::from(DB::selectOne(
            $cte . ' select count(*) as c from changes where rn = 1',
            $bindings,
        ))->int('c');

        $rows = DB::select(
            $cte . '
            select shop_book_id, title, shop, prev_price, new_price, change, scraped_at
            from changes
            where rn = 1
            order by abs(change) desc, scraped_at desc
            offset :offset limit :limit',
            [
                ...$bindings,
                'offset' => ($input->page - 1) * $input->perPage,
                'limit' => $input->perPage,
            ],
        );

        $changes = [];
        foreach ($rows as $raw) {
            $row = DatabaseRow::from($raw);
            $changes[] = new PriceChange(
                shopBookId: $row->int('shop_book_id'),
                title: $row->string('title'),
                shop: $row->string('shop'),
                previousPrice: $row->float('prev_price'),
                newPrice: $row->float('new_price'),
                change: $row->float('change'),
                scrapedAt: $row->dateTime('scraped_at'),
            );
        }

        return new Page($changes, $total, $input->page, $input->perPage);
    }
}
