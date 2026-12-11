<?php

namespace App\Actions\Intake;

use Illuminate\Database\QueryException;

/**
 * Reads the refusals of the questionnaire checks at filing (issue #260;
 * Q97): SQLSTATE 23514 with a message that starts "questionnaire:" or
 * "answers:". Anything else is not one of them.
 */
final class AnswerErrors
{
    /**
     * The database's reason, in English for staff, or null when $e is not
     * a refused answer.
     */
    public static function reason(QueryException $e): ?string
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        if ($e->getCode() !== '23514' || preg_match('/\b((?:answers|questionnaire): [^\n]+)/', $message, $m) !== 1) {
            return null;
        }

        return trim($m[1]);
    }
}
