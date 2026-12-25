<?php

declare(strict_types=1);

namespace App\Issues;

/**
 * What `books:validate` can find wrong with a shop book.
 *
 * A new case also needs a severity and a description in IssueMetadata.
 */
enum ValidatorIssueType: string
{
    case ActiveNoPrice = 'active_no_price';
    case BookNoMetadata = 'book_no_metadata';
    case BookNoSignals = 'book_no_signals';
    case FormatIsDimensions = 'format_is_dimensions';
    case InStockNoPrice = 'in_stock_no_price';
    case IsbnDuplicate = 'isbn_duplicate';
    case MatchIsbnDrift = 'match_isbn_drift';
    case NoPriceHistory = 'no_price_history';
    case NonBookHasIsbn = 'non_book_has_isbn';
    case NonProductActive = 'non_product_active';
    case OrphanNoUrl = 'orphan_no_url';
    case PriceZero = 'price_zero';
    case SlugDiacriticLoss = 'slug_diacritic_loss';
    case SlugTitleMismatch = 'slug_title_mismatch';
    case StaleActive = 'stale_active';
    case TitleAuthorDuplicate = 'title_author_duplicate';
    case UnmatchedHasIsbn = 'unmatched_has_isbn';
    case UnreachableActive = 'unreachable_active';
    case UrlAliases = 'url_aliases';
    case YearOutOfRange = 'year_out_of_range';

    /**
     * What the finding is about. Part of the unique key of validation_issues, so renaming one reopens its findings.
     */
    public function field(): string
    {
        return match ($this) {
            self::ActiveNoPrice, self::InStockNoPrice, self::PriceZero => 'price',
            self::BookNoMetadata => 'metadata',
            self::BookNoSignals, self::NonBookHasIsbn => 'type',
            self::FormatIsDimensions => 'format',
            self::IsbnDuplicate, self::MatchIsbnDrift => 'isbn',
            self::NoPriceHistory => 'price_history',
            self::NonProductActive, self::UnreachableActive => 'url_type',
            self::OrphanNoUrl, self::UrlAliases => 'url',
            self::SlugDiacriticLoss, self::SlugTitleMismatch => 'slug',
            self::StaleActive => 'last_seen_at',
            self::TitleAuthorDuplicate => 'title_author',
            self::UnmatchedHasIsbn => 'match_status',
            self::YearOutOfRange => 'year',
        };
    }

    /**
     * Broken slugs are the shop's to fix, so they start out acknowledged.
     */
    public function initialState(): LifecycleState
    {
        return $this === self::SlugDiacriticLoss ? LifecycleState::Acknowledged : LifecycleState::New;
    }
}
