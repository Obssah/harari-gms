<?php

namespace App\Actions\Cases;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The offices the search page offers in its office filter (screen C04;
 * issue #1209): the active offices the person's scope covers, every one
 * for a regional scope, by code. The filter only narrows the hits: what
 * the person may find is still decided by cases.search_cases under RLS.
 */
final class SearchOffices
{
    /** @return array<string, string> office id => "CODE · name", by code */
    public function for(StaffUser $user): array
    {
        /** @var list<object{id: string, code: string, name: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT o.id, o.code, o.name
               FROM directory.offices o
              WHERE o.active
                AND EXISTS (SELECT 1 FROM access.staff_scopes s
                             WHERE s.staff_user_id = access.current_staff_id() AND (s.office_id IS NULL OR s.office_id = o.id))
              ORDER BY o.code',
        ));

        $offices = [];
        foreach ($rows as $row) {
            $offices[$row->id] = "{$row->code} · {$row->name}";
        }

        return $offices;
    }
}
