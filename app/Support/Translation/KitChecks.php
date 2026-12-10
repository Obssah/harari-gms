<?php

namespace App\Support\Translation;

/**
 * The checks the kit import makes before saving a string (issue #94;
 * i18n.md §3.3, §4.2). The database repeats the placeholder and plural
 * checks (config.edit_ui_translation); these give a reason per key instead
 * of one failed import.
 */
final class KitChecks
{
    public const ETHIOPIC = ['har', 'am'];

    public const LATIN = ['om'];

    /** Text more than this many times the English length gets a warning (layout). */
    public const LENGTH_FACTOR = 1.5;

    /**
     * Laravel's :name placeholders, sorted and distinct, as
     * config.placeholders() reads them.
     *
     * @return list<string>
     */
    public static function placeholders(string $text): array
    {
        preg_match_all('/:([A-Za-z_][A-Za-z0-9_]*)/', $text, $m);
        $names = array_values(array_unique($m[1]));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * Whether the letters are in the locale's script, once placeholders and
     * plural ranges are taken out: ok, mixed (some letters of the other
     * script: a warning) or wrong (none of the expected script: rejected).
     * Text with no letters at all, such as ":date, :time", is ok.
     */
    public static function script(string $locale, string $text): string
    {
        $letters = (string) preg_replace(['/:[A-Za-z_][A-Za-z0-9_]*/', '/(^|\|)[\{\[][^\[\]\{\}]*[\}\]]/'], '', $text);
        $ethiopic = preg_match_all('/\p{Ethiopic}/u', $letters);
        $latin = preg_match_all('/\p{Latin}/u', $letters);
        [$expected, $other] = in_array($locale, self::ETHIOPIC, true) ? [$ethiopic, $latin] : [$latin, $ethiopic];

        return match (true) {
            $expected === 0 && $other > 0 => 'wrong',
            $other > 0 => 'mixed',
            default => 'ok',
        };
    }

    public static function tooLong(string $english, string $text): bool
    {
        return mb_strlen($text) > self::LENGTH_FACTOR * mb_strlen($english);
    }
}
