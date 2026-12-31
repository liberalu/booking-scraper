<?php

declare(strict_types=1);

namespace App\Parsers\Ibiblioteka;

use App\Parsers\Value;

/**
 * The catalogue record behind a book, which says more than the fields the API names.
 */
final readonly class Unimarc
{
    private const string STYLE_FIELD = 'unimarc-field';
    private const string STYLE_SUBFIELD = 'unimarc-subfield';
    private const string STYLE_TEXT = 'unimarc-text';
    private const string ISBN = '010';
    private const string LANGUAGE = '101';
    private const string PUBLICATION = '210';
    private const array TITLE_NOTES = ['304', '305'];
    private const string PARENT = '461';
    private const string PARENT_CODE = '1001';
    private const string UNIFORM_TITLE = '500';
    private const string ORIGINAL_TITLE = '/^(?:Versta iš|Orig(?:inalo|\.) antr(?:aštė|\.))\s*:\s*(.+)$/u';
    private const string TRANSLATION = 'vertimas';
    private const string BOUND = '/^\(?įr\b/iu';
    private const string HARDCOVER = 'hardcover';

    /**
     * Withdrawn and mistyped codes. The API names every other language, and
     * leaves these out without a word.
     */
    private const array UNNAMED_LANGUAGES = [
        'cze' => 'čekų',
        'dut' => 'olandų',
        'slo' => 'slovakų',
        'ger' => 'vokiečių',
        'rum' => 'rumunų, moldavų',
        'tar' => 'totorių',
        'tuk' => 'turkmėnų',
        'cmn' => 'kinų',
        'cnr' => 'juodkalniečių',
        'fur' => 'friulų',
        'lit#' => 'lietuvių',
        'lit##' => 'lietuvių',
        'lit.' => 'lietuvių',
        'Lit' => 'lietuvių',
        'eng#' => 'anglų',
        'eng##' => 'anglų',
        'rus#' => 'rusų',
        'deu#' => 'vokiečių',
        'nor#' => 'norvegų',
    ];

    /**
     * @param list<array{tag: string, subfields: list<array{code: string, value: string}>}> $fields
     */
    private function __construct(
        public ?string $text,
        private array $fields,
    ) {
    }

    public static function from(mixed $content): self
    {
        $lines = [];
        $fields = [];
        foreach (Value::listOfMaps(Value::map($content)['htmlLines'] ?? null) as $line) {
            $text = '';
            $tag = '';
            $code = '';
            $subfields = [];
            foreach (Value::listOfMaps($line['htmlFragments'] ?? null) as $fragment) {
                $value = Value::scalarString($fragment['text'] ?? null) ?? '';
                $text .= $value;
                $style = $fragment['style'] ?? null;
                if ($style === self::STYLE_FIELD && $tag !== '') {
                    // A linked record's field sits inside $1: "$1" and "001" make the code "1001".
                    $code .= $value;
                } elseif ($style === self::STYLE_FIELD) {
                    $tag = $value;
                } elseif ($style === self::STYLE_SUBFIELD) {
                    $code = ltrim($value, '$');
                } elseif ($style === self::STYLE_TEXT) {
                    $subfields[] = [
                        'code' => $code,
                        'value' => trim(preg_replace('/\s+/u', ' ', $value) ?? $value),
                    ];
                }
            }
            $lines[] = rtrim($text);
            $fields[] = [
                'tag' => $tag,
                'subfields' => $subfields,
            ];
        }

        return new self(Value::nonEmptyString(implode("\n", $lines)), $fields);
    }

    /**
     * The languages of the book the API could not name.
     *
     * @return list<string>
     */
    public function unnamedLanguages(): array
    {
        return $this->languagesIn('a');
    }

    /**
     * The languages it was translated from that the API could not name.
     *
     * @return list<string>
     */
    public function unnamedOriginalLanguages(): array
    {
        return $this->languagesIn('c');
    }

    /**
     * The note keeps the title as printed; the uniform title drops its article.
     */
    public function originalTitle(): ?string
    {
        foreach (self::TITLE_NOTES as $tag) {
            foreach ($this->fields($tag) as $field) {
                if (preg_match(self::ORIGINAL_TITLE, self::first($field, 'a') ?? '', $match) === 1) {
                    return $match[1];
                }
            }
        }
        foreach ($this->fields(self::UNIFORM_TITLE) as $field) {
            if (str_starts_with(self::first($field, 'm') ?? '', self::TRANSLATION)) {
                return self::first($field, 'a');
            }
        }

        return null;
    }

    /**
     * The library marks only bound copies, so null is unknown, not paperback. A
     * record whose ISBNs differ in this covers both.
     */
    public function binding(): ?string
    {
        $isbns = $this->fields(self::ISBN);

        return $isbns !== [] && array_all(
            $isbns,
            static fn (array $field): bool => preg_match(self::BOUND, self::first($field, 'b') ?? '') === 1,
        ) ? self::HARDCOVER : null;
    }

    /**
     * Who made the copy, for what libraries record or digitise themselves. With
     * no year of its own ($h) that name is only the printer.
     */
    public function producer(): ?string
    {
        foreach ($this->fields(self::PUBLICATION) as $field) {
            if (self::first($field, 'c') === null && self::first($field, 'h') !== null) {
                return self::first($field, 'g');
            }
        }

        return null;
    }

    /**
     * The code of the multi-volume work this is a volume of, which the API sometimes leaves out.
     */
    public function parentCode(): ?string
    {
        return self::first(array_merge(...$this->fields(self::PARENT)), self::PARENT_CODE);
    }

    /**
     * @return list<string>
     */
    private function languagesIn(string $code): array
    {
        $names = [];
        foreach (array_merge(...$this->fields(self::LANGUAGE)) as $subfield) {
            $name = $subfield['code'] === $code ? self::UNNAMED_LANGUAGES[$subfield['value']] ?? null : null;
            if ($name !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return list<list<array{code: string, value: string}>>
     */
    private function fields(string $tag): array
    {
        return array_column(
            array_filter($this->fields, static fn (array $field): bool => $field['tag'] === $tag),
            'subfields',
        );
    }

    /**
     * @param list<array{code: string, value: string}> $subfields
     */
    private static function first(array $subfields, string $code): ?string
    {
        foreach ($subfields as $subfield) {
            if ($subfield['code'] === $code) {
                return Value::nonEmptyString($subfield['value']);
            }
        }

        return null;
    }
}
