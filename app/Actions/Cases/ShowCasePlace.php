<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * Where and when the matter happened, for the header band of the case
 * workspace (screen C05: "Land Administration Bureau · Amir-Nur woreda";
 * issue #1183): the woreda and kebele the case was filed for, by name,
 * and the incident date the filer gave. Read in the person's RLS context:
 * cases.cases' staff_read policy gives only a case they may see, so any
 * other case, or a tombstoned one, is not found. Not the map point.
 */
final class ShowCasePlace
{
    /**
     * @return array{woreda: ?string, kebele: ?string, incident_date: ?string}
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        /** @var ?object{woreda: ?string, kebele: ?string, incident_date: ?string} $row */
        $row = StaffContext::run($user->id, fn (): ?object => DB::selectOne(
            'SELECT w.name AS woreda, k.name AS kebele, c.incident_date::text AS incident_date
             FROM cases.cases c
             LEFT JOIN directory.woredas w ON w.id = c.woreda_id
             LEFT JOIN directory.kebeles k ON k.id = c.kebele_id
             WHERE c.id = ?::uuid AND c.tombstoned_at IS NULL',
            [$caseId],
        ));

        if ($row === null) {
            throw new CaseNotFound('No such case.');
        }

        return ['woreda' => $row->woreda, 'kebele' => $row->kebele, 'incident_date' => $row->incident_date];
    }
}
