<?php

namespace App\Actions\Cases;

use Illuminate\Support\Facades\DB;

/**
 * The nightly exclusion re-check (issue #665; threat model §6.8; Q188),
 * on the worker, as gms_worker: every case's exclusions are derived
 * again, any drift is repaired and audited, and the run is recorded.
 */
final class CheckExclusions
{
    /**
     * @return array{cases_checked: int, cases_repaired: int, missing: int, extra: int}
     */
    public function handle(): array
    {
        /** @var object{cases_checked: int, cases_repaired: int, missing: int, extra: int} $row */
        $row = DB::transaction(fn () => DB::selectOne('SELECT * FROM cases.check_exclusions()'));

        return [
            'cases_checked' => (int) $row->cases_checked,
            'cases_repaired' => (int) $row->cases_repaired,
            'missing' => (int) $row->missing,
            'extra' => (int) $row->extra,
        ];
    }
}
