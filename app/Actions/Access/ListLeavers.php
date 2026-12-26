<?php

namespace App\Actions\Access;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The leavers and the ended roles for D12, joiners and leavers (issue
 * #1233; Q109), for an administrator in force: every disabled account,
 * newest first, with when it was disabled, and the roles that ended for
 * people still active, newest first. Disabling an account ends its roles
 * and sessions in the same transaction (DisableStaff), so those roles are
 * not listed again. No case appears here.
 */
final class ListLeavers
{
    public const MAX_ROLES = 100;

    /**
     * @return array{leavers: list<array{id: string, name: string, disabled_at: string}>, ended_roles: list<array{staff_user_id: string, name: string, role: string, scope_kind: string, scope_id: ?string, scope_locale: ?string, ended_at: string}>}
     *
     * @throws InvalidArgumentException when the person is not an administrator in force
     */
    public function handle(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            if (! (bool) DB::scalar('SELECT access.staff_administers()')) {
                throw new InvalidArgumentException('Only an administrator in force reads the joiners and leavers.');
            }

            /** @var list<object{id: string, name: string, disabled_at: string}> $leavers */
            $leavers = DB::select(
                "SELECT id, name, disabled_at FROM access.staff_users WHERE status = 'disabled' ORDER BY disabled_at DESC, name, id",
            );
            /** @var list<object{staff_user_id: string, name: string, role: string, scope_kind: string, scope_id: ?string, scope_locale: ?string, ended_at: string}> $ended */
            $ended = DB::select(
                "SELECT r.staff_user_id, s.name, r.role, r.scope_kind, r.scope_id, r.scope_locale, r.valid_to AS ended_at
                 FROM access.role_assignments r JOIN access.staff_users s ON s.id = r.staff_user_id
                 WHERE r.valid_to IS NOT NULL AND r.valid_to <= now() AND s.status = 'active'
                 ORDER BY r.valid_to DESC, s.name, r.id
                 LIMIT ?",
                [self::MAX_ROLES],
            );

            return [
                'leavers' => array_map(fn (object $r): array => ['id' => $r->id, 'name' => $r->name, 'disabled_at' => $r->disabled_at], $leavers),
                'ended_roles' => array_map(fn (object $r): array => [
                    'staff_user_id' => $r->staff_user_id, 'name' => $r->name, 'role' => $r->role, 'scope_kind' => $r->scope_kind,
                    'scope_id' => $r->scope_id, 'scope_locale' => $r->scope_locale, 'ended_at' => $r->ended_at,
                ], $ended),
            ];
        });
    }
}
