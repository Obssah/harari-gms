<?php

namespace App\Actions\Access;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * The staff accounts and the role catalogue behind screen D11 (issue #420;
 * staff-console-map.md §5): each account with its status, whether its
 * authenticator is set up, and its roles in force. It holds no case data,
 * and no password or authenticator secret. lastSignIns() adds when each
 * account last signed in (issue #448).
 */
final class StaffAccounts
{
    /**
     * Every staff account, by name, with its roles in force.
     *
     * @return list<array{id: string, name: string, email: string, status: string, mfa: bool, locked: bool, roles: list<array{assignment_id: string, role: string, scope_kind: string, scope_id: ?string, scope_locale: ?string, valid_from: string}>}>
     *
     * @throws JsonException
     */
    public function list(StaffUser $user): array
    {
        /** @var list<object{id: string, name: string, email: string, status: string, mfa: bool, locked: bool, roles: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "SELECT s.id, s.name, s.email, s.status, s.mfa_confirmed_at IS NOT NULL AS mfa, s.locked_at IS NOT NULL AS locked,
                    coalesce((SELECT jsonb_agg(jsonb_build_object('assignment_id', r.id, 'role', r.role, 'scope_kind', r.scope_kind,
                                'scope_id', r.scope_id, 'scope_locale', r.scope_locale, 'valid_from', r.valid_from)
                              ORDER BY r.role, r.valid_from)
                              FROM access.role_assignments r
                              WHERE r.staff_user_id = s.id AND now() <@ tstzrange(r.valid_from, r.valid_to)), '[]'::jsonb)::text AS roles
             FROM access.staff_users s
             ORDER BY s.name, s.id",
        ));

        return array_map(function (object $r): array {
            /** @var list<array{assignment_id: string, role: string, scope_kind: string, scope_id: ?string, scope_locale: ?string, valid_from: string}> $roles */
            $roles = json_decode($r->roles, true, 512, JSON_THROW_ON_ERROR);

            return [
                'id' => $r->id, 'name' => $r->name, 'email' => $r->email, 'status' => $r->status,
                'mfa' => $r->mfa, 'locked' => $r->locked, 'roles' => $roles,
            ];
        }, $rows);
    }

    /**
     * When each staff account last signed in, from the audit log's
     * auth.signed_in events (issue #448; Q163), keyed by account id; an
     * account that never signed in is left out. Administrators only: the
     * database refuses anyone else.
     *
     * @return array<string, string>
     */
    public function lastSignIns(StaffUser $user): array
    {
        /** @var list<object{staff_user_id: string, signed_in_at: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT staff_user_id, signed_in_at FROM access.staff_last_sign_ins() WHERE signed_in_at IS NOT NULL',
        ));

        $times = [];
        foreach ($rows as $row) {
            $times[$row->staff_user_id] = $row->signed_in_at;
        }

        return $times;
    }

    /**
     * Each role, with the scope kinds it may have, by role.
     *
     * @return array<string, list<string>>
     */
    public function catalogue(StaffUser $user): array
    {
        /** @var list<object{role: string, scope_kinds: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT role, array_to_json(scope_kinds)::text AS scope_kinds FROM access.role_catalogue ORDER BY role',
        ));

        $catalogue = [];
        foreach ($rows as $row) {
            /** @var list<string> $kinds */
            $kinds = json_decode($row->scope_kinds, true, 512, JSON_THROW_ON_ERROR);
            $catalogue[$row->role] = $kinds;
        }

        return $catalogue;
    }
}
