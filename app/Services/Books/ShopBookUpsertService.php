<?php

declare(strict_types=1);

namespace App\Services\Books;

use App\DTO\FieldChange;
use App\DTO\ScrapedBook;
use App\DTO\UpsertResult;
use App\Enums\MatchStatus;
use App\Enums\ShopBookCondition;
use App\Models\ShopBook;
use App\Parsers\ParserRegistry;
use App\Parsers\StatesOriginalPrice;
use App\Repositories\ShopBookRelationsRepository;
use App\Repositories\ShopBookRepository;
use App\Support\AuthorNames;
use App\Support\BookClassifier;
use App\Support\UrlUtils;
use Illuminate\Support\Facades\Date;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Turns one scraped page into a new or an updated listing.
 */
final readonly class ShopBookUpsertService
{
    private const string ACTION_CREATED = 'created';
    private const string ACTION_UPDATED = 'updated';

    public function __construct(
        private LoggerInterface $logger = new NullLogger(),
        private ShopBookRepository $shopBooks = new ShopBookRepository(),
        private ShopBookRelationsRepository $relations = new ShopBookRelationsRepository(),
    ) {
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $properties
     */
    public function upsert(
        int $shopId,
        string $url,
        string $title,
        array $data = [],
        ?array $properties = null,
        ?int $runId = null,
    ): UpsertResult {
        $url = UrlUtils::normalize($url);
        $scraped = ScrapedBook::from($data);
        $properties ??= [];

        $shopBook = $this->locate($shopId, $url, $scraped->sku);
        $result = $shopBook instanceof ShopBook
            ? $this->update($shopBook, $url, $title, $scraped, $properties, $runId)
            : $this->create($shopId, $url, $title, $scraped, $properties, $runId);

        $this->relations->syncAttributes($result->shopBook->id, $properties);
        if ($scraped->author !== null) {
            $this->relations->syncAuthors($result->shopBook->id, AuthorNames::split($scraped->author));
        }

        return $result;
    }

    /**
     * The SKU wins over the URL, so a renamed slug updates the listing it always was.
     */
    private function locate(int $shopId, string $url, ?string $sku): ?ShopBook
    {
        $bySku = $sku !== null && $sku !== '' ? $this->shopBooks->findBySku($shopId, $sku) : null;
        if ($bySku?->url === $url) {
            return $bySku;
        }

        $byUrl = $this->shopBooks->findByUrl($shopId, $url);
        if (!$byUrl instanceof ShopBook) {
            return $bySku;
        }
        if (!$bySku instanceof ShopBook) {
            return $byUrl;
        }

        $this->logger->warning(
            'upsert_shop_book: stale SKU {sku} detached from shop_book {stale} '
            . '(url={staleUrl}) — URL {url} already owned by shop_book {owner}. '
            . 'Likely cause: shop reassigned slug after wrong slug was scraped.',
            [
                'sku' => $sku,
                'stale' => $bySku->id,
                'staleUrl' => $bySku->url,
                'url' => $url,
                'owner' => $byUrl->id,
            ],
        );
        $bySku->sku = null;
        $this->shopBooks->save($bySku);

        return $byUrl;
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function create(
        int $shopId,
        string $url,
        string $title,
        ScrapedBook $scraped,
        array $properties,
        ?int $runId,
    ): UpsertResult {
        $shopBook = new ShopBook([
            'shop_id' => $shopId,
            'url' => $url,
            'title' => $title,
            ...$scraped->trackedColumns(),
            ...$scraped->untrackedColumns(),
            'last_run_action' => self::ACTION_CREATED,
            'created_run_id' => $runId,
            'first_seen_at' => Date::now('UTC'),
        ]);
        $shopBook->type = $scraped->type ?? $this->inferType($shopBook, $properties);
        $this->markSeen($shopBook, $scraped, $runId);

        return new UpsertResult($shopBook, true, null, []);
    }

    /**
     * A thin category scrape must not erase what the product page gave, so only reported values are written.
     *
     * @param array<string, mixed> $properties
     */
    private function update(
        ShopBook $shopBook,
        string $url,
        string $title,
        ScrapedBook $scraped,
        array $properties,
        ?int $runId,
    ): UpsertResult {
        $oldPrice = $shopBook->price;
        $oldIsbn = $shopBook->isbn;

        $changes = [];
        $tracked = [
            'url' => $url,
            'title' => $this->isCutFrom($title, $shopBook->title) ? $shopBook->title : $title,
            ...$this->reported($scraped->trackedColumns()),
        ];
        foreach ($tracked as $field => $new) {
            $old = $shopBook->getAttribute($field);
            if ($old !== $new) {
                $changes[] = FieldChange::between($field, $old, $new);
            }
        }
        $shopBook->fill([...$tracked, ...$this->reported($scraped->untrackedColumns())]);

        if ($this->discountEnded($shopBook, $scraped)) {
            $shopBook->price_original = null;
        }

        if ($shopBook->isbn !== $oldIsbn) {
            $changes = [...$changes, ...$this->unlinkFromForeignCanonical($shopBook)];
        }

        if ($scraped->type !== null) {
            $shopBook->type = $scraped->type;
        } elseif ($scraped->format !== null) {
            $shopBook->type = $this->inferType($shopBook, $properties);
        }

        $shopBook->last_run_action = self::ACTION_UPDATED;
        $this->markSeen($shopBook, $scraped, $runId);

        return new UpsertResult($shopBook, false, $oldPrice, $changes);
    }

    private function discountEnded(ShopBook $shopBook, ScrapedBook $scraped): bool
    {
        if ($scraped->price === null || $scraped->priceOriginal !== null || $shopBook->price_original === null) {
            return false;
        }

        $shop = $shopBook->shop->name;

        return ParserRegistry::has($shop) && is_a(ParserRegistry::for($shop), StatesOriginalPrice::class, true);
    }

    private function markSeen(ShopBook $shopBook, ScrapedBook $scraped, ?int $runId): void
    {
        $shopBook->condition = ShopBookCondition::fromTitle($shopBook->title)->value;
        $shopBook->in_stock = $scraped->inStock;
        $shopBook->last_run_id = $runId;
        $shopBook->last_seen_at = Date::now('UTC');
        $shopBook->is_active = true;
        $shopBook->inactive_since = null;

        $this->shopBooks->save($shopBook);
    }

    /**
     * Matching never re-evaluates an existing link, so a listing whose new ISBN
     * its canonical book does not own has to be unlinked here.
     *
     * @return list<FieldChange>
     */
    private function unlinkFromForeignCanonical(ShopBook $shopBook): array
    {
        if ($shopBook->isbn === null
            || $shopBook->book_id === null
            || $this->shopBooks->canonicalOwnsIsbn($shopBook->book_id, $shopBook->isbn)) {
            return [];
        }

        $changes = [FieldChange::between('book_id', $shopBook->book_id, null)];
        if ($shopBook->match_status !== MatchStatus::Unmatched->value) {
            $changes[] = FieldChange::between(
                'match_status',
                $shopBook->match_status,
                MatchStatus::Unmatched->value,
            );
        }
        $shopBook->book_id = null;
        $shopBook->match_status = MatchStatus::Unmatched->value;

        return $changes;
    }

    /**
     * Listing pages cut long titles ("Ilgas pavadin..."); the product page has the whole one.
     */
    private function isCutFrom(string $title, string $full): bool
    {
        $stem = preg_replace('/\s*(?:\.{3}|…)$/u', '', $title);

        return is_string($stem)
            && $stem !== ''
            && $stem !== $title
            && $stem !== $full
            && str_starts_with($full, $stem);
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function inferType(ShopBook $shopBook, array $properties): string
    {
        return BookClassifier::inferType([
            'title' => $shopBook->title,
            'author' => $shopBook->author,
            'isbn' => $shopBook->isbn,
            'year' => $shopBook->year,
            'format' => $shopBook->format,
            'categories' => $shopBook->categories,
            'pages' => $properties['pages'] ?? null,
            'cover_type' => $properties['cover_type'] ?? null,
            'translator' => $properties['translator'] ?? null,
            'narrator' => $properties['narrator'] ?? null,
            'duration' => $properties['duration'] ?? null,
        ]);
    }

    /**
     * @template T
     *
     * @param  array<string, T|null> $columns
     * @return array<string, T>
     */
    private function reported(array $columns): array
    {
        return array_filter($columns, static fn (mixed $value): bool => $value !== null);
    }
}
