<?php

namespace App\Support\Text;

/**
 * The body of a citizen page (screens A27 and A29; Q131) as blocks to show
 * (issue #1112). The body stays plain text, never HTML; three plain-text
 * forms are understood, so a long page can be read:
 *
 * - a blank line starts a new block;
 * - a block of one line that starts "## " is a heading;
 * - a block whose every line starts "- " is a list, one item a line;
 * - any other block is a paragraph, its own line breaks kept.
 */
final class PageBlocks
{
    /**
     * @return list<array{kind: 'h2'|'ul'|'p', text: string, items: list<string>}>
     */
    public static function parse(string $body): array
    {
        $blocks = [];
        foreach (preg_split('/\n\s*\n/', str_replace(["\r\n", "\r"], "\n", $body)) ?: [] as $raw) {
            $block = trim($raw);
            if ($block === '') {
                continue;
            }
            $lines = explode("\n", $block);
            if (count($lines) === 1 && str_starts_with($block, '## ') && trim(substr($block, 3)) !== '') {
                $blocks[] = ['kind' => 'h2', 'text' => trim(substr($block, 3)), 'items' => []];
            } elseif (self::isList($lines)) {
                $items = array_map(fn (string $line): string => trim(substr(trim($line), 2)), $lines);
                $blocks[] = ['kind' => 'ul', 'text' => '', 'items' => $items];
            } else {
                $blocks[] = ['kind' => 'p', 'text' => $block, 'items' => []];
            }
        }

        return $blocks;
    }

    /** @param  list<string>  $lines */
    private static function isList(array $lines): bool
    {
        foreach ($lines as $line) {
            $line = trim($line);
            if (! str_starts_with($line, '- ') || trim(substr($line, 2)) === '') {
                return false;
            }
        }

        return true;
    }
}
