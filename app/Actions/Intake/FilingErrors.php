<?php

namespace App\Actions\Intake;

use Illuminate\Database\QueryException;

/**
 * Reads the refusals of the checks at filing: SQLSTATE 23514 with a reason
 * that starts "questionnaire:" or "answers:" (issue #260; Q97), or
 * "category:" (issue #262; Q98). Anything else is none of them.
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

    private static function reason(QueryException $e, string $prefix): ?string
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        if ($e->getCode() !== '23514' || preg_match('/\b('.$prefix.': [^\n]+)/', $message, $m) !== 1) {
            return null;
        }

        return trim($m[1]);
    }
}
