<?php

declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

final class Markdown
{
    /**
     * Whitespace as Python's str.strip() sees it, incl. NBSP. Never hand this
     * to trim(): it works byte-wise, and NBSP's lead byte 0xC2 is shared with
     * every U+0080–U+00BF character — trim() turned "·" into a lone 0xB7 and
     * PostgreSQL rejected the row as invalid UTF-8.
     */
    private const string BLANKS = '[ \t\n\r\0\x0B\x{00A0}]';

    private const string BREAK = "  \n";
    private const array BLOCKS = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote',
        'hr', 'pre', 'table', 'div',
    ];

    public static function fromHtml(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }
        if (!str_contains($html, '<')) {
            $trimmed = trim($html);

            return $trimmed !== '' ? $trimmed : null;
        }

        $html = preg_replace('/<(?![a-zA-Z\/!?])/', '&lt;', $html) ?? $html;

        $document = new DOMDocument();

        $previous = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<?xml encoding="UTF-8"?><div id="__root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->getElementById('__root');
        if (!$root instanceof DOMElement) {
            $trimmed = trim(strip_tags($html));

            return $trimmed !== '' ? $trimmed : null;
        }

        $markdown = self::normaliseBlankLines(self::pyTrim(self::children($root)));

        return $markdown === '' ? null : $markdown;
    }

    private static function children(DOMNode $node): string
    {
        $out = '';
        $gap = false;
        foreach ($node->childNodes as $child) {

            if ($child instanceof DOMText && self::isBlank((string) $child->nodeValue)) {
                $gap = true;

                continue;
            }
            $rendered = match (true) {
                $child instanceof DOMText => self::text($child->nodeValue ?? ''),
                $child instanceof DOMElement => self::render($child),
                default => '',
            };
            if ($rendered === '') {
                continue;
            }
            if ($out !== '' && (self::isBlock($child) || self::endsBlock($out))) {
                $out = rtrim($out, "\n") . "\n\n";
            } elseif ($gap) {
                $out = self::spaced($out);
            }
            $out .= $rendered;
            $gap = false;
        }

        return $gap && !self::isBlock($node) ? self::spaced($out) : $out;
    }

    /**
     * Blank text between two inline elements still separates their words.
     */
    private static function spaced(string $text): string
    {
        return self::rtrimBlanks($text) === $text ? $text . ' ' : $text;
    }

    private static function isBlock(DOMNode $node): bool
    {
        return $node instanceof DOMElement
            && in_array($node->nodeName, self::BLOCKS, true);
    }

    private static function endsBlock(string $text): bool
    {
        return str_ends_with($text, "\n\n");
    }

    private static function render(DOMElement $node): string
    {
        $tag = $node->nodeName;

        return match (true) {
            $tag === 'br' => self::BREAK,
            $tag === 'hr' => "---\n\n",
            $tag === 'p' => self::block(self::children($node)),
            in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true) => self::heading((int) substr($tag, 1), self::children($node)),
            $tag === 'b' || $tag === 'strong' => self::wrap(self::children($node), '**'),
            $tag === 'i' || $tag === 'em' => self::wrap(self::children($node), '*'),
            $tag === 'a' => self::link($node),
            $tag === 'img' => self::image($node),
            $tag === 'ul' || $tag === 'ol' => self::list($node, $tag === 'ol'),
            $tag === 'blockquote' => self::blockquote(self::children($node)),
            $tag === 'pre' => self::pre($node),
            $tag === 'table' => self::table($node),
            $tag === 'script' || $tag === 'style' => '',
            default => self::children($node),
        };
    }

    private static function text(string $value): string
    {
        $collapsed = preg_replace('/[ \t\r\n\f\x0B]+/u', ' ', $value) ?? $value;

        return str_replace(['*', '_'], ['\\*', '\\_'], $collapsed);
    }

    private static function wrap(string $inner, string $marker): string
    {
        $trimmed = self::pyTrim($inner);
        if ($trimmed === '') {

            return $inner === '' ? '' : ' ';
        }

        $lead = self::ltrimBlanks($inner) !== $inner ? ' ' : '';
        $tail = self::rtrimBlanks($inner) !== $inner ? ' ' : '';

        return $lead . $marker . $trimmed . $marker . $tail;
    }

    private static function block(string $inner): string
    {
        $endsWithBreak = str_ends_with($inner, self::BREAK);
        $trimmed = $endsWithBreak
            ? rtrim($inner, " \t\n\r\0\x0B")
            : self::pyTrim($inner);
        $trimmed = self::ltrimBlanks($trimmed);

        return $trimmed === '' ? '' : $trimmed . "\n\n";
    }

    private static function pyTrim(string $text): string
    {
        return self::rtrimBlanks(self::ltrimBlanks($text));
    }

    private static function ltrimBlanks(string $text): string
    {
        return preg_replace('/^' . self::BLANKS . '+/u', '', $text) ?? $text;
    }

    private static function rtrimBlanks(string $text): string
    {
        return preg_replace('/' . self::BLANKS . '+$/u', '', $text) ?? $text;
    }

    private static function isBlank(string $text): bool
    {
        return self::pyTrim($text) === '';
    }

    private static function heading(int $level, string $inner): string
    {
        $trimmed = self::pyTrim($inner);

        return $trimmed === '' ? '' : str_repeat('#', $level) . ' ' . $trimmed . "\n\n";
    }

    private static function link(DOMElement $node): string
    {
        $text = self::pyTrim(self::children($node));
        $href = $node->getAttribute('href');
        if ($href === '') {
            return $text;
        }

        return "[{$text}]({$href})";
    }

    private static function image(DOMElement $node): string
    {
        $src = $node->getAttribute('src');
        if ($src === '') {
            return '';
        }

        return '![' . $node->getAttribute('alt') . "]({$src})";
    }

    private static function list(DOMElement $node, bool $ordered): string
    {
        $lines = [];
        $index = 1;
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && in_array($child->nodeName, ['ul', 'ol'], true)) {
                $lines[] = rtrim(self::render($child), "\n");

                continue;
            }
            if (!$child instanceof DOMElement || $child->nodeName !== 'li') {
                continue;
            }
            $content = self::pyTrim(self::children($child));
            if ($content === '') {
                continue;
            }
            $lines[] = ($ordered ? "{$index}. " : '* ') . $content;
            $index++;
        }

        return $lines === [] ? '' : implode("\n", $lines) . "\n\n";
    }

    private static function blockquote(string $inner): string
    {
        $trimmed = self::pyTrim($inner);
        if ($trimmed === '') {
            return '';
        }
        $quoted = array_map(
            static fn (string $line): string => $line === '' ? '>' : "> {$line}",
            explode("\n", $trimmed),
        );

        return implode("\n", $quoted) . "\n\n";
    }

    private static function pre(DOMElement $node): string
    {

        $text = rtrim(self::rawText($node), "\n");

        return "```\n{$text}\n```\n\n";
    }

    private static function rawText(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return $node->data;
        }
        if (in_array($node->nodeName, ['script', 'style'], true)) {
            return '';
        }

        return implode('', array_map(self::rawText(...), iterator_to_array($node->childNodes)));
    }

    private static function table(DOMElement $node): string
    {
        $rows = [];
        foreach ($node->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof DOMElement
                    && in_array($cell->nodeName, ['th', 'td'], true)) {
                    $cells[] = self::pyTrim(self::children($cell));
                }
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }
        if ($rows === []) {
            return '';
        }

        $lines = ['| ' . implode(' | ', $rows[0]) . ' |'];
        $lines[] = '|' . str_repeat(' --- |', count($rows[0]));
        foreach (array_slice($rows, 1) as $row) {
            $lines[] = '| ' . implode(' | ', $row) . ' |';
        }

        return implode("\n", $lines) . "\n\n";
    }

    private static function normaliseBlankLines(string $text): string
    {
        return preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    }
}
