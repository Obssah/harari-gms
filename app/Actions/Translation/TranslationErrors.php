<?php

namespace App\Actions\Translation;

use App\Domain\Translation\TranslationAccessRefused;
use App\Domain\Translation\TranslationNotFound;
use App\Support\Database\DatabaseWords;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

/**
 * Turns what config.edit_ui_translation and config.approve_ui_translation
 * raise into exceptions the D14 page can show (issue #445). A refusal keeps
 * the database's words, which name the locale or the key; the query
 * exception stays as the previous one.
 */
final class TranslationErrors
{
    public static function map(QueryException $e): Throwable
    {
        $words = DatabaseWords::of($e);

        return match ($e->getCode()) {
            '42501' => new TranslationAccessRefused($words ?? 'You may not work on this string.', previous: $e),
            'P0002' => new TranslationNotFound($words ?? 'There is no such string.', previous: $e),
            '22023' => new InvalidArgumentException($words ?? 'The translation does not fit.', previous: $e),
            default => $e,
        };
    }
}
