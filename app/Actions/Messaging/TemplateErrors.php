<?php

namespace App\Actions\Messaging;

use App\Domain\Messaging\NoTemplateDraft;
use App\Domain\Messaging\TemplateChangeRefused;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

/**
 * Turns what the message template functions raise into exceptions the D08
 * page can show (issue #438). A refusal keeps the database's words, which
 * name the locale or say why; the query exception stays as the previous
 * one.
 */
final class TemplateErrors
{
    public static function map(QueryException $e): Throwable
    {
        $words = self::words($e);

        return match ($e->getCode()) {
            '42501' => new TemplateChangeRefused($words ?? 'You may not change this template.', previous: $e),
            'P0002' => new NoTemplateDraft('There is no draft to approve.', previous: $e),
            '22023' => new InvalidArgumentException($words ?? 'The template text does not fit.', previous: $e),
            default => $e,
        };
    }

    /** The database's own message, as a sentence, or null. */
    private static function words(QueryException $e): ?string
    {
        if (preg_match('/ERROR:\s+(.+?)(?: \(Connection: |\n|$)/', $e->getMessage(), $m) !== 1) {
            return null;
        }

        return ucfirst(rtrim(trim($m[1]), '.')).'.';
    }
}
