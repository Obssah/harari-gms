<?php

namespace App\Actions\Intake;

use Illuminate\Database\QueryException;

/**
 * Reads the refusals of the checks at filing: SQLSTATE 23514 with a reason
 * that starts "questionnaire:" or "answers:" (issue #260; Q97), or
 * "category:" (issue #262; Q98); and the refusals of the party named at
 * filing (SQLSTATE 22023; issue #948). Anything else is none of them.
 */
final class FilingErrors
{
    /** Why the answers do not fit the questionnaire, in English for staff, or null. */
    public static function answers(QueryException $e): ?string
    {
        return self::reason($e, '(?:answers|questionnaire)');
    }

    /** Why the case cannot be filed on its category, in English for staff, or null. */
    public static function category(QueryException $e): ?string
    {
        return self::reason($e, 'category');
    }

    /**
     * Why the party named at filing was refused (A09; ADR-0035; issue
     * #948), or null: SQLSTATE 22023 from intake.name_filing_party. A hint
     * refusal is "hint"; an unknown office or official, or a party of the
     * wrong shape, is "party".
     *
     * @return 'party'|'hint'|null
     */
    public static function party(QueryException $e): ?string
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        if ($e->getCode() !== '22023') {
            return null;
        }
        if (preg_match('/\b(?:the hint is text|a hint is only for an official the filer cannot name|the hint has at most \d+ characters)\b/', $message) === 1) {
            return 'hint';
        }
        if (preg_match('/\b(?:no such office|no such official|the party is an office, and an official or a hint)\b/', $message) === 1) {
            return 'party';
        }

        return null;
    }

    private static function reason(QueryException $e, string $prefix): ?string
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        if ($e->getCode() !== '23514' || preg_match('/\b('.$prefix.': [^\n]+)/', $message, $m) !== 1) {
            return null;
        }

        return trim($m[1]);
    }
}
