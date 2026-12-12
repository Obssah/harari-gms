<?php

namespace App\Actions\Ai;

use Illuminate\Support\Facades\DB;

/**
 * Daily, on the worker (issue #301; Q111): suggestions nobody decided are
 * counted as ignored once their case is closed or they are older than
 * DAYS days, so D15's rates have a fixed denominator.
 */
final class IgnoreUnansweredSuggestions
{
    public const DAYS = 14;

    public function handle(int $days = self::DAYS): int
    {
        return (int) DB::scalar('SELECT ai.ignore_unanswered_suggestions(make_interval(days => ?))', [$days]);
    }
}
