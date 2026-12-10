<?php

/* Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Domain/Translation/Support/Glossary.php. Changes: takes the approved terms of one locale as a list instead of querying a GlossaryTerm model, so it is pure and the caller decides which terms count (approved, active); check() no longer takes a locale. */

namespace App\Support\Translation;

/**
 * Which approved glossary terms an English text uses, and whether a
 * translation follows them (issue #98; i18n.md §4.1 rule 4). English terms
 * are matched as whole words, case aside; the approved term must appear in
 * the translation as written, case aside.
 */
final class Glossary
{
    /**
     * @param  list<array{en: string, term: string, notes: string}>  $terms  the approved terms of one locale
     */
    public function __construct(private readonly array $terms) {}

    /**
     * @return list<array{en: string, term: string, notes: string, followed: bool}>
     */
    public function check(string $english, string $translation): array
    {
        $found = [];
        foreach ($this->terms as $entry) {
            if (preg_match('/(?<![\pL\pN])'.preg_quote($entry['en'], '/').'(?![\pL\pN])/iu', $english) !== 1) {
                continue;
            }
            $found[] = $entry + ['followed' => $translation === '' || mb_stripos($translation, $entry['term']) !== false];
        }

        return $found;
    }

    /** Whether a translated text misses an approved term. */
    public function breaks(string $english, string $translation): bool
    {
        foreach ($this->check($english, $translation) as $use) {
            if (! $use['followed']) {
                return true;
            }
        }

        return false;
    }
}
