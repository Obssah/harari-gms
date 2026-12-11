<?php

namespace App\Actions\Access;

use App\Domain\Access\RoleChangeRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The role requests on the D11 page (issue #250; Q92), for an
 * administrator: the pending ones first, oldest first, so none waits
 * unseen; then the decided ones, newest first.
 */
final class ListRoleRequests
{
    public const MAX_ROWS = 200;

    /**
     * @return list<array{id: string, staff_user_id: string, staff_name: string, role: string, scope_kind: string, scope_id: ?string, scope_locale: ?string, reason: string, requested_by: string, requested_by_name: string, requested_at: string, decision: ?string, decided_by: ?string, decided_at: ?string, decision_reason: ?string, assignment_id: ?string}>
     *
     * @throws RoleChangeRefused|InvalidArgumentException
     */
    public function handle(StaffUser $administrator, int $limit = 50): array
    {
        if ($limit < 1 || $limit > self::MAX_ROWS) {
            throw new InvalidArgumentException('List 1 to '.self::MAX_ROWS.' role requests.');
        }

        $rows = StaffContext::run($administrator->id, function () use ($limit): ?array {
            if (! (bool) DB::scalar('SELECT access.staff_administers()')) {
                return null;
            }

            /** @var list<object{id: string, staff_user_id: string, staff_name: string, role: string, scope_kind: string, scope_id: ?string, scope_locale: ?string, reason: string, requested_by: string, requested_by_name: string, requested_at: string, decision: ?string, decided_by: ?string, decided_at: ?string, decision_reason: ?string, assignment_id: ?string}> $found */
            $found = DB::select(
                'SELECT r.id, r.staff_user_id, p.name AS staff_name, r.role, r.scope_kind, r.scope_id, r.scope_locale, r.reason,
                        r.requested_by, q.name AS requested_by_name, r.requested_at,
                        r.decision, r.decided_by, r.decided_at, r.decision_reason, r.assignment_id
                 FROM access.role_requests r
                 JOIN access.staff_users p ON p.id = r.staff_user_id
                 JOIN access.staff_users q ON q.id = r.requested_by
                 ORDER BY (r.decision IS NULL) DESC,
                          CASE WHEN r.decision IS NULL THEN r.requested_at END ASC,
                          r.decided_at DESC, r.id DESC
                 LIMIT ?',
                [$limit],
            );

            return $found;
        });
        if ($rows === null) {
            throw new RoleChangeRefused('Only an administrator reads role requests.');
        }

        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'id' => $row->id,
                'staff_user_id' => $row->staff_user_id,
                'staff_name' => $row->staff_name,
                'role' => $row->role,
                'scope_kind' => $row->scope_kind,
                'scope_id' => $row->scope_id,
                'scope_locale' => $row->scope_locale,
                'reason' => $row->reason,
                'requested_by' => $row->requested_by,
                'requested_by_name' => $row->requested_by_name,
                'requested_at' => $row->requested_at,
                'decision' => $row->decision,
                'decided_by' => $row->decided_by,
                'decided_at' => $row->decided_at,
                'decision_reason' => $row->decision_reason,
                'assignment_id' => $row->assignment_id,
            ];
        }

        return $list;
    }
}
