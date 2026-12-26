<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * When the shops selling one book disagree about it.
 */
final class ShopConflicts
{
    /**
     * A HAVING over `shop_books` grouped by `book_id`. Spelling is not a
     * disagreement: names are compared the way `hf-match.jsx` compares them on
     * the book page, so keep the two in step. The word keys are built only for
     * groups whose raw values differ, because the statistics read every book.
     */
    public const string HAVING = "count(distinct lower(title)) filter (where condition = 'new') > 1"
        . ' or count(distinct year) > 1'
        . ' or (count(distinct lower(author)) > 1 and (' . self::AUTHOR_KEYS . ') > 1)'
        . ' or (count(distinct lower(publisher)) > 1 and (' . self::PUBLISHER_KEYS . ') > 1)';

    /**
     * The words of `value`, lower-case and without diacritics.
     */
    private const string WORDS = "regexp_split_to_table(regexp_replace(normalize(translate(lower(value), 'øł', 'ol'), NFD),"
        . " '[\\u0300-\\u036f]', '', 'g'), '[^[:alnum:]]+')";

    /**
     * Word order and a "(1907–2002)" or "(sud.)" suffix do not matter.
     */
    private const string AUTHOR_KEYS = "select count(distinct (select string_agg(word, ' ' order by word)"
        . ' from ' . self::WORDS . " as word where word <> ''))"
        . " from (select regexp_replace(name, '\\([^)]*\\)', ' ', 'g') as value"
        . ' from unnest(array_agg(distinct author)) as name) as names';

    /**
     * Legal form, "leidykla" and Lithuanian case endings do not matter.
     */
    private const string PUBLISHER_KEYS = "select count(distinct (select string_agg(stem, ' ' order by stem)"
        . " from (select regexp_replace(word, '^(.{2,}?)[aeiouy]+s?$', '\\1') as stem"
        . ' from ' . self::WORDS . " as word where word <> '' and word !~ '^(uab|vsi|leidykl|leidyb)') as stems))"
        . ' from unnest(array_agg(distinct publisher)) as value';
}
