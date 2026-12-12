<?php

namespace App\Support\Database;

use Illuminate\Database\QueryException;

/**
 * The message a database function raised, as a sentence a console page
 * can show (issues #438, #445): "ERROR:  only a reviewer for am approves"
 * becomes "Only a reviewer for am approves."
 */
final class DatabaseWords
{
    public static function of(QueryException $e): ?string
    {
        if (preg_match('/ERROR:\s+(.+?)(?: \(Connection: |\n|$)/', $e->getMessage(), $m) !== 1) {
            return null;
        }

        return ucfirst(rtrim(trim($m[1]), '.')).'.';
    }
}
