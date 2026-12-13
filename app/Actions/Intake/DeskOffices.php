<?php

namespace App\Actions\Intake;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The desks an intake clerk may file at, for the C14 page (#568; Q83):
 * the active offices their scope covers (a regional scope covers all), as
 * intake.register_assisted_case decides. Nothing for anyone who is not an
 * intake clerk in force.
 */
final class DeskOffices
{
    /** @return array<string, string> office id => "CODE · name", by code */
    public function for(StaffUser $clerk): array
    {
        /** @var list<object{id: string, code: string, name: string}> $rows */
        $rows = StaffContext::run($clerk->id, fn (): array => DB::select(
            "SELECT o.id, o.code, o.name
               FROM directory.offices o
              WHERE o.active
                AND sla.staff_acts_as(ARRAY['intake_clerk']) IS NOT NULL
                AND EXISTS (SELECT 1 FROM access.staff_scopes s
                             WHERE s.staff_user_id = access.current_staff_id() AND (s.office_id IS NULL OR s.office_id = o.id))
              ORDER BY o.code",
        ));

        $offices = [];
        foreach ($rows as $row) {
            $offices[$row->id] = "{$row->code} · {$row->name}";
        }

        return $offices;
    }
}
