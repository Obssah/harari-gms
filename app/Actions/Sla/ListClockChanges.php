<?php

namespace App\Actions\Sla;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * Clock changes on a case, for the C05 page (issue #538; sla-escalation.md
 * §2.3; Q67): whether one is waiting, because the case's category or
 * urgent flag changed while its resolution clock runs, and the confirmed
 * ones, newest first, with the resolution days before and after, the
 * reason, and who confirmed and when. It runs in the staff RLS context,
 * so it reads only a case the person can see.
 */
final class ListClockChanges
{
    /**
     * @return array{waiting: bool, changes: list<array{from_days: int, to_days: int, reason: ?string, confirmed_by_name: ?string, confirmed_at: string}>}
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $caseId) !== 1) {
            throw new CaseNotFound('No such case.');
        }

        return StaffContext::run($user->id, function () use ($caseId): array {
            /** @var ?object{waiting: bool} $case */
            $case = DB::selectOne(
                "SELECT EXISTS (SELECT 1 FROM sla.case_clocks k WHERE k.case_id = c.id AND k.kind = 'resolution' AND k.stopped_at IS NULL)
                        AND sla.policy_version_at(c.category_id, c.is_urgent, c.created_at) IS NOT NULL
                        AND sla.policy_version_at(c.category_id, c.is_urgent, c.created_at) IS DISTINCT FROM c.sla_policy_version_id AS waiting
                 FROM cases.cases c
                 WHERE c.id = ?::uuid AND c.tombstoned_at IS NULL",
                [$caseId],
            );
            if ($case === null) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{from_days: int, to_days: int, reason: ?string, confirmed_by_name: ?string, confirmed_at: string}> $rows */
            $rows = DB::select(
                'SELECT f.resolution_days AS from_days, t.resolution_days AS to_days, pc.reason,
                        u.name AS confirmed_by_name, pc.confirmed_at
                 FROM sla.policy_changes pc
                 JOIN sla.sla_policy_versions f ON f.id = pc.from_version_id
                 JOIN sla.sla_policy_versions t ON t.id = pc.to_version_id
                 LEFT JOIN access.staff_users u ON u.id = pc.confirmed_by
                 WHERE pc.case_id = ?::uuid
                 ORDER BY pc.confirmed_at DESC, pc.id DESC',
                [$caseId],
            );

            return [
                'waiting' => $case->waiting,
                'changes' => array_map(fn (object $row): array => [
                    'from_days' => $row->from_days,
                    'to_days' => $row->to_days,
                    'reason' => $row->reason,
                    'confirmed_by_name' => $row->confirmed_by_name,
                    'confirmed_at' => $row->confirmed_at,
                ], $rows),
            ];
        });
    }
}
