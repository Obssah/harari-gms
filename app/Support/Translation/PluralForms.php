<?php

namespace App\Support\Translation;

/**
 * Plural strings in the translator kit (issue #94; i18n.md §3.4).
 * Translators never edit pipes: the kit gives one unit per form, and the
 * import builds the pipe string again.
 *
 * - English with two plain forms ("a|b") gives the units key#one and
 *   key#other. The translation is stored as plain "a|b" as well, so the
 *   locale's own plural rule picks the form at run time.
 * - English whose forms carry Laravel ranges ("{0} …|{1} …|[2,*] …") gives
 *   numbered units (key#1, key#2, …), and the translation keeps the same
 *   ranges, which the import puts back.
 * - Anything else is a single unit, the key itself.
 */
final class PluralForms
{
    /** Laravel MessageSelector's range prefix, with the space after it. */
    private const RANGE = '/^[\{\[]([^\[\]\{\}]*)[\}\]]\s*/';

    /**
     * @return list<array{name: string, prefix: string, text: string}>
     */
    public static function split(string $english): array
    {
        $segments = explode('|', $english);
        if (count($segments) === 1) {
            return [['name' => '', 'prefix' => '', 'text' => $english]];
        }

        $prefixes = array_map(fn (string $segment): string => preg_match(self::RANGE, $segment, $m) === 1 ? $m[0] : '', $segments);
        $named = count($segments) === 2 && $prefixes === ['', ''];

        $forms = [];
        foreach ($segments as $i => $segment) {
            $forms[] = [
                'name' => $named ? ($i === 0 ? 'one' : 'other') : (string) ($i + 1),
                'prefix' => $prefixes[$i],
                'text' => substr($segment, strlen($prefixes[$i])),
            ];
        }

        return $forms;
    }

    public static function unitId(string $key, string $form): string
    {
        return $form === '' ? $key : "{$key}#{$form}";
    }

    /**
     * A stored translation, split into the forms of its English.
     *
     * @return array<string, string> form name → text, without range prefixes
     */
    public static function splitTranslation(string $english, string $translation): array
    {
        $forms = self::split($english);
        if (count($forms) === 1) {
            return ['' => $translation];
        }

        $segments = $translation === '' ? [] : explode('|', $translation);
        $out = [];
        foreach ($forms as $i => $form) {
            $out[$form['name']] = (string) preg_replace(self::RANGE, '', $segments[$i] ?? '');
        }

        return $out;
    }

    /**
     * The stored string for the forms a translator gave.
     *
     * @param  array<string, string>  $texts  form name → text
     */
    public static function join(string $english, array $texts): string
    {
        $parts = [];
        foreach (self::split($english) as $form) {
            $parts[] = $form['prefix'].($texts[$form['name']] ?? '');
        }

        return implode('|', $parts);
    }
}
