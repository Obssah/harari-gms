<?php

namespace App\Support\Locale;

use Illuminate\Translation\MessageSelector;

/**
 * Plural rules for the GMS locales (i18n.md §3.4; issue #96).
 *
 * Laravel's MessageSelector has rules for en, om and am, but none for har:
 * its default branch returns 0, so every Harari plural would show its first
 * form. CLDR has no Harari rule either. Until the client's translators
 * answer Q33, Harari follows the Amharic rule (working assumption A26):
 * the first form for 0 and 1, the second for everything else.
 *
 * Checked against laravel/framework v13.46.0.
 */
final class GmsMessageSelector extends MessageSelector
{
    /** Locales that borrow another locale's rule: locale → rule. */
    public const BORROWED_RULES = ['har' => 'am'];

    /**
     * @param  string  $locale
     * @param  int|float  $number
     */
    public function getPluralIndex($locale, $number): int
    {
        return parent::getPluralIndex(self::BORROWED_RULES[$locale] ?? $locale, $number);
    }
}
