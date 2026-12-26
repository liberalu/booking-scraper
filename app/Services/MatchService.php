<?php

declare(strict_types=1);

namespace App\Services;

use App\DTO\MatchResult;
use App\Models\ShopBook;
use App\Repositories\MatchingRepository;
use App\Support\Config;
use Throwable;

/**
 * Links listings to canonical books, and makes a canonical for an ISBN that has none.
 */
final class MatchService
{
    private const int DEFAULT_TRUST = 50;

    /**
     * @var array<int, int> by shop id
     */
    private array $trust = [];

    public function __construct(
        private readonly MatchingRepository $matching,
    ) {
    }

    public static function synthesisEnabled(): bool
    {
        return getenv('MATCH_SYNTHESIS_ENABLED') === '1';
    }

    public function run(string $shopName, ?bool $synthesis = null): MatchResult
    {
        $booksLinked = $this->isbnMatch($shopName);
        $authorsLinked = $this->authorBackfill($shopName);
        $synthesised = 0;

        if ($synthesis ?? self::synthesisEnabled()) {
            $synthesised = $this->synthesise();
            $booksLinked += $this->isbnMatch($shopName);
        }

        return new MatchResult($booksLinked, $authorsLinked, $synthesised);
    }

    public function isbnMatch(string $shopName): int
    {
        return $this->matching->linkByIsbn($shopName);
    }

    public function authorBackfill(string $shopName): int
    {
        return $this->matching->linkAuthors($shopName);
    }

    /**
     * The most trusted shop describes the new canonical; the first shop to name a publisher names it.
     */
    public function synthesise(): int
    {
        $synthesised = 0;
        foreach ($this->matching->isbnsWithoutCanonical() as $isbn) {
            $listings = $this->matching->listingsWithIsbn($isbn);
            if ($listings === []) {
                continue;
            }

            $publisher = $this->earliestPublisher($listings);
            $this->matching->createCanonical(
                $isbn,
                $this->mostTrusted($listings),
                $publisher === null ? null : $this->matching->publisherId($publisher),
            );
            $synthesised++;
        }

        return $synthesised;
    }

    /**
     * New copies first ('new' sorts before 'used'), then the most trusted shop.
     *
     * @param non-empty-list<ShopBook> $listings
     */
    private function mostTrusted(array $listings): ShopBook
    {
        usort($listings, fn (ShopBook $a, ShopBook $b): int => [$a->condition, $this->trustOf($b)] <=> [$b->condition, $this->trustOf($a)]);

        return $listings[0];
    }

    /**
     * @param non-empty-list<ShopBook> $listings
     */
    private function earliestPublisher(array $listings): ?string
    {
        usort($listings, static fn (ShopBook $a, ShopBook $b): int => $a->first_seen_at <=> $b->first_seen_at);

        return array_find($listings, static fn (ShopBook $listing): bool => $listing->publisher !== null)?->publisher;
    }

    private function trustOf(ShopBook $listing): int
    {
        return $this->trust[$listing->shop_id] ??= $this->configuredTrust($listing->shop->name);
    }

    private function configuredTrust(string $shopName): int
    {
        try {
            return Config::forShop($shopName)->matchTrust(self::DEFAULT_TRUST);
        } catch (Throwable) {
            return self::DEFAULT_TRUST;
        }
    }
}
