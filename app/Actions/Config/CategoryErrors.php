<?php

namespace App\Actions\Config;

use App\Domain\Config\CategoryChangeRefused;
use App\Domain\Config\CategoryKeyTaken;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

/**
 * Turns what a write to config.categories raises into exceptions the D03
 * page can show (issue #254).
 */
final class CategoryErrors
{
    public static function map(QueryException $e): Throwable
    {
        return match ($e->getCode()) {
            '42501' => new CategoryChangeRefused('Only a content owner adds or changes categories.', previous: $e),
            '23505' => new CategoryKeyTaken('Another category already has this key.', previous: $e),
            '23514', '23502', '23503', '22P02', '22001' => new InvalidArgumentException(
                'A category needs a key of lowercase letters, digits and underscores, a name of 2 to 160 characters, '
                .'an active routing office if any, a known sensitivity, and at most three levels without loops.',
                previous: $e,
            ),
            default => $e,
        };
    }
}
