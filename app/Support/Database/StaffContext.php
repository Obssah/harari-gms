<?php

namespace App\Support\Database;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The RLS context of a staff request (architecture.md §4.2,
 * data-model.md §5.2): one transaction, with app.staff_id set for exactly
 * that transaction (set_config(..., true)), so it can never leak into the
 * next request on a pooled connection.
 */
final class StaffContext
{
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function run(string $staffId, Closure $callback): mixed
    {
        return DB::transaction(function () use ($staffId, $callback): mixed {
            DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);

            return $callback();
        });
    }
}
