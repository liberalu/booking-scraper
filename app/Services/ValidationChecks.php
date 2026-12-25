<?php

declare(strict_types=1);

namespace App\Services;

use App\Discovery\UrlType;
use App\DTO\ValidationFinding;
use App\Issues\ValidatorIssueType;
use App\Models\BookIsbn;
use App\Models\DiscoveredUrl;
use App\Models\ShopBook;
use App\Models\ValidationIssue;
use App\Repositories\ValidationRepository;
use App\Support\ValidationRules;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Support\Facades\Date;

/**
 * Decides what is wrong with the books of a shop.
 */
final readonly class ValidationChecks
{
    /**
     * Two cadences of the crawler's stale sweep (CrawlerQueueRepository::STALE_SWEEP_DAYS).
     */
    private const int STALE_AFTER_DAYS = 28;

    public function __construct(
        private ValidationRepository $books,
    ) {
    }

    /**
     * @return list<ValidationFinding>
     */
    public function all(int $shopId): array
    {
        return [
            ...$this->duplicates($shopId),
            ...$this->slugs($shopId),
            ...$this->completeness($shopId),
            ...$this->correctness($shopId),
            ...$this->classification($shopId),
            ...$this->staleness($shopId),
            ...$this->matching($shopId),
            ...$this->aliases($shopId),
        ];
    }

    /**
     * @return Generator<int, ValidationFinding>
     */
    public function duplicates(int $shopId): Generator
    {
        foreach ($this->books->sharingAnIsbn($shopId) as $book) {
            yield ValidationFinding::on($book, ValidatorIssueType::IsbnDuplicate, $book->isbn);
        }
        foreach ($this->books->sharingTitleAndAuthor($shopId) as $book) {
            yield ValidationFinding::on($book, ValidatorIssueType::TitleAuthorDuplicate, "{$book->title} / {$book->author}");
        }
    }

    /**
     * @return Generator<int, ValidationFinding>
     */
    public function slugs(int $shopId): Generator
    {
        foreach ($this->books->titles($shopId) as $book) {
            $slug = ValidationRules::slugFromUrl($book->url);
            if (ValidationRules::looksDiacriticLossy($slug, $book->title)) {
                yield ValidationFinding::on($book, ValidatorIssueType::SlugDiacriticLoss, $slug);
            } elseif (ValidationRules::shouldFlagSlugTitle($slug, $book->title)) {
                yield ValidationFinding::on($book, ValidatorIssueType::SlugTitleMismatch, $slug);
            }
        }
    }

    /**
     * @return Generator<int, ValidationFinding>
     */
    public function completeness(int $shopId): Generator
    {
        foreach ($this->books->withoutPrice($shopId) as $book) {
            yield ValidationFinding::on($book, ValidatorIssueType::ActiveNoPrice);
            yield ValidationFinding::on($book, ValidatorIssueType::InStockNoPrice);
        }
        foreach ($this->books->withoutPriceHistory($shopId) as $book) {
            yield ValidationFinding::on($book, ValidatorIssueType::NoPriceHistory);
        }
        foreach ($this->books->withoutMetadata($shopId) as $book) {
            if ($this->looksNonBook($book)) {
                continue;
            }
            yield ValidationFinding::on($book, ValidatorIssueType::BookNoMetadata);
            if ($book->format === null) {
                yield ValidationFinding::on($book, ValidatorIssueType::BookNoSignals);
            }
        }
    }

    /**
     * @return Generator<int, ValidationFinding>
     */
    public function correctness(int $shopId): Generator
    {
        foreach ($this->books->withImplausibleYear($shopId) as $book) {
            yield ValidationFinding::on($book, ValidatorIssueType::YearOutOfRange, (string) $book->year);
        }
        foreach ($this->books->withZeroPrice($shopId) as $book) {
            yield ValidationFinding::on($book, ValidatorIssueType::PriceZero, '0');
        }
        foreach ($this->books->withDimensionsAsFormat($shopId) as $book) {
            yield ValidationFinding::on($book, ValidatorIssueType::FormatIsDimensions, $book->format);
        }
    }

    /**
     * @return Generator<int, ValidationFinding>
     */
    public function classification(int $shopId): Generator
    {
        foreach ($this->books->nonBooksWithIsbn($shopId) as $book) {
            if (!$this->looksNonBook($book)) {
                yield ValidationFinding::on($book, ValidatorIssueType::NonBookHasIsbn, $book->isbn);
            }
        }
        foreach ($this->books->withUrlOfType($shopId, UrlType::NonProduct) as $book) {
            yield ValidationFinding::on($book, ValidatorIssueType::NonProductActive, UrlType::NonProduct->value);
        }
    }

    /**
     * @return Generator<int, ValidationFinding>
     */
    public function staleness(int $shopId): Generator
    {
        $horizon = Date::now('UTC')->subDays(self::STALE_AFTER_DAYS);
        foreach ($this->books->lastSeenBefore($shopId, $horizon) as $book) {
            yield ValidationFinding::on($book, ValidatorIssueType::StaleActive, $this->isoTimestamp($book->last_seen_at));
        }
        foreach ($this->books->withUrlOfType($shopId, UrlType::Unreachable) as $book) {
            yield ValidationFinding::on($book, ValidatorIssueType::UnreachableActive, UrlType::Unreachable->value);
        }
        foreach ($this->books->withoutUrl($shopId) as $book) {
            yield ValidationFinding::on($book, ValidatorIssueType::OrphanNoUrl, $book->url);
        }
    }

    /**
     * @return Generator<int, ValidationFinding>
     */
    public function matching(int $shopId): Generator
    {
        foreach ($this->books->unmatchedWithIsbn($shopId) as $book) {
            yield ValidationFinding::on($book, ValidatorIssueType::UnmatchedHasIsbn, $book->isbn);
        }
        foreach ($this->books->driftedFromLinkedBook($shopId) as $book) {
            // An ISBN-13 names the linked book better than its ISBN-10.
            $linked = $book->book?->isbns->sortByDesc(static fn (BookIsbn $isbn): string => $isbn->isbn_type)->first();
            yield ValidationFinding::on(
                $book,
                ValidatorIssueType::MatchIsbnDrift,
                $book->isbn . ValidationIssue::ISBN_DRIFT_SEPARATOR . $linked?->isbn,
            );
        }
    }

    /**
     * @return Generator<int, ValidationFinding>
     */
    public function aliases(int $shopId): Generator
    {
        foreach ($this->books->withOtherUrls($shopId) as $book) {
            $aliases = $book->discoveredUrls->filter(
                static fn (DiscoveredUrl $url): bool => ValidationRules::isGenuineUrlAlias($book->url, $url->url),
            );
            if ($aliases->isNotEmpty()) {
                yield ValidationFinding::on($book, ValidatorIssueType::UrlAliases, (string) $aliases->count());
            }
        }
    }

    private function looksNonBook(ShopBook $book): bool
    {
        return ValidationRules::titleIndicatesNonBook($book->title)
            || ValidationRules::categoriesIndicateNonBook($book->categories);
    }

    private function isoTimestamp(CarbonInterface $at): string
    {
        return $at->format($at->micro === 0 ? 'Y-m-d\TH:i:sP' : 'Y-m-d\TH:i:s.uP');
    }
}
