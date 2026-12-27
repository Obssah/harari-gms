<?php

namespace App\Support\Guide;

/**
 * One sentence of a user guide, cut into plain and bold parts, so a view
 * prints every part escaped and the bold ones inside <strong>, never as
 * raw HTML (no "{!!" in views). Two things are bold:
 *
 * - text between two "**" marks, as the staff guide writes a button's name
 *   (a placeholder inside it is filled, and stays bold);
 * - a :placeholder filled from $values, as the citizen guide names a
 *   button by the button's own translation, so the guide always quotes the
 *   words the reader sees on the screen, in the reader's language.
 */
final class GuideText
{
    /**
     * @param  array<string, string>  $values  placeholder name => the text it stands for
     * @return list<array{text: string, bold: bool}>
     */
    public static function parts(string $text, array $values = []): array
    {
        $parts = [];
        $chunks = preg_split('/(\*\*[^*]+\*\*)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        foreach ($chunks === false ? [$text] : $chunks as $chunk) {
            if (preg_match('/^\*\*([^*]+)\*\*$/u', $chunk, $bold) === 1) {
                // A bold run may hold a placeholder too ("**Step 5, :review.**"): all of it stays bold.
                $parts[] = ['text' => implode('', array_column(self::fill($bold[1], $values), 'text')), 'bold' => true];

                continue;
            }

            foreach (self::fill($chunk, $values) as $part) {
                $parts[] = $part;
            }
        }

        return self::join($parts);
    }

    /**
     * The sentence as plain text, for an image's alt text or a search: the
     * marks taken out and the placeholders filled.
     *
     * @param  array<string, string>  $values
     */
    public static function plain(string $text, array $values = []): string
    {
        return implode('', array_map(fn (array $part): string => $part['text'], self::parts($text, $values)));
    }

    /**
     * @param  array<string, string>  $values
     * @return list<array{text: string, bold: bool}>
     */
    private static function fill(string $chunk, array $values): array
    {
        if ($values === []) {
            return [['text' => $chunk, 'bold' => false]];
        }

        // The longest names first, so ":file_online" is not read as ":file".
        $names = array_keys($values);
        usort($names, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $pattern = '/:('.implode('|', array_map(fn (string $name): string => preg_quote($name, '/'), $names)).')(?![a-z0-9_])/u';

        $parts = [];
        $pieces = preg_split($pattern, $chunk, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($pieces === false ? [$chunk] : $pieces as $i => $piece) {
            if ($i % 2 === 1) {
                $parts[] = ['text' => $values[$piece], 'bold' => true];
            } elseif ($piece !== '') {
                $parts[] = ['text' => $piece, 'bold' => false];
            }
        }

        return $parts;
    }

    /**
     * Neighbouring parts of the same kind as one.
     *
     * @param  list<array{text: string, bold: bool}>  $parts
     * @return list<array{text: string, bold: bool}>
     */
    private static function join(array $parts): array
    {
        $out = [];
        foreach ($parts as $part) {
            $last = array_key_last($out);
            if ($last !== null && $out[$last]['bold'] === $part['bold']) {
                $out[$last]['text'] .= $part['text'];
            } else {
                $out[] = $part;
            }
        }

        return $out;
    }
}
