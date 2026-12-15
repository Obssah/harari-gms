<?php

namespace App\Actions\Sms;

use App\Domain\Sms\SmsKeyword;
use Illuminate\Support\Facades\DB;

/**
 * The keyword a text on the short code starts with (ADR-0036 point 3;
 * part d2; Q280, Q295): a Latin keyword in any language, else an alias
 * approved in D08 for one language or more. An alias tells the language
 * of the replies when only one language has it. A word that two keywords
 * share is no keyword: the linter refuses such a clash on save, so it
 * can only come from texts approved before.
 */
final class MatchSmsKeyword
{
    /**
     * @return array{keyword: ?SmsKeyword, locale: ?string}
     */
    public function handle(#[\SensitiveParameter] string $text): array
    {
        $first = SmsKeyword::normalise(SmsKeyword::firstWord($text));
        $latin = SmsKeyword::tryFrom($first);
        if ($latin !== null || $first === '') {
            return ['keyword' => $latin, 'locale' => null];
        }

        /** @var list<object{template: string, locale: string, text: string}> $rows */
        $rows = DB::select('SELECT template, locale, text FROM citizen.sms_keyword_aliases()');
        $found = [];
        foreach ($rows as $row) {
            $keyword = SmsKeyword::ofTemplate($row->template);
            if ($keyword !== null && in_array($first, SmsKeyword::aliasesIn($row->text), true)) {
                $found[$keyword->value][$row->locale] = true;
            }
        }

        if (count($found) !== 1) {
            return ['keyword' => null, 'locale' => null];
        }
        $locales = array_keys((array) reset($found));

        return ['keyword' => SmsKeyword::from((string) array_key_first($found)), 'locale' => count($locales) === 1 ? (string) $locales[0] : null];
    }
}
