<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| When each staff account last signed in, for D11 (issue #448; Q163):
| access.staff_last_sign_ins(). Fixtures by the test superuser; the read as
| gms_staff with the person's own app.staff_id. Synthetic people only.
*/

/** A staff member with the given regional roles. */
function lsiStaff(string $name, array $roles = []): string
{
    $id = test()->staff($name);
    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from) VALUES (?, ?, 'region', ?, ?, ?)",
            [$id, $role, test()->granter, test()->approver, now()->subDay()],
        );
    }

    return $id;
}

/** Appends an audit event now, as the audit writer would. */
function lsiEvent(string $kind, string $actorRef, string $action): void
{
    DB::select("SELECT audit.append(?, ?::uuid, NULL, ?, NULL, NULL, '{}'::jsonb, NULL)", [$kind, $actorRef, $action]);
}

/** A sign-in a day before this transaction, put in with the chain trigger off. */
function lsiSignInYesterday(string $staffId): void
{
    DB::statement('ALTER TABLE audit.events DISABLE TRIGGER events_chain');
    DB::insert(
        "INSERT INTO audit.events (id, occurred_at, actor_kind, actor_ref, action, prev_hash, hash)
         VALUES ((SELECT coalesce(max(id), 0) + 1000 FROM audit.events), now() - interval '1 day', 'staff', ?, 'auth.signed_in',
                 decode(repeat('ab', 32), 'hex'), decode(repeat('ab', 32), 'hex'))",
        [$staffId],
    );
    DB::statement('ALTER TABLE audit.events ENABLE TRIGGER events_chain');
}

/** @return array<string, ?string> signed_in_at by staff id, as $staffId sees it */
function lsiRead(?string $staffId): array
{
    return test()->asRole('gms_staff', $staffId, function (): array {
        $times = [];
        foreach (DB::select("SELECT staff_user_id, to_char(signed_in_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS at FROM access.staff_last_sign_ins()") as $row) {
            $times[$row->staff_user_id] = $row->at;
        }

        return $times;
    });
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Lsi');
    $this->approver = $this->staff('Approver Lsi');
    $this->admin = lsiStaff('Admin Lsi', ['administrator']);
    $this->now = (string) DB::scalar("SELECT to_char(now() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')");
});

it('gives an administrator every account with its newest sign-in, or none, leavers too', function () {
    $officer = lsiStaff('Officer Lsi', ['case_officer']);
    $never = lsiStaff('Never Lsi');
    $leaver = lsiStaff('Leaver Lsi');
    lsiEvent('staff', $leaver, 'auth.signed_in');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$leaver]);
    lsiSignInYesterday($officer);
    lsiEvent('staff', $officer, 'auth.signed_in');
    lsiSignInYesterday($this->admin);

    $times = lsiRead($this->admin);
    $yesterday = (string) DB::scalar("SELECT to_char((now() - interval '1 day') AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')");

    expect($times)->toHaveCount((int) DB::scalar('SELECT count(*) FROM access.staff_users'))
        ->and($times[$officer])->toBe($this->now)
        ->and($times[$this->admin])->toBe($yesterday)
        ->and($times[$leaver])->toBe($this->now)
        ->and(array_key_exists($never, $times))->toBeTrue()
        ->and($times[$never])->toBeNull();
});

it('counts only the person\'s own sign-in events', function () {
    $officer = lsiStaff('Officer Lsi', ['case_officer']);
    lsiEvent('staff', $officer, 'auth.sign_in_failed');
    lsiEvent('staff', $officer, 'auth.account_locked');
    lsiEvent('system', $officer, 'auth.signed_in');
    lsiEvent('staff', $this->admin, 'auth.signed_in');

    $times = lsiRead($this->admin);

    expect($times[$officer])->toBeNull()
        ->and($times[$this->admin])->toBe($this->now);
});

it('refuses anyone who is not an active administrator', function () {
    $officer = lsiStaff('Officer Lsi', ['case_officer', 'auditor', 'dpo']);
    $leaver = lsiStaff('Leaver Lsi', ['administrator']);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$leaver]);

    foreach ([$officer, $leaver, null] as $who) {
        expect(fn () => lsiRead($who))->toThrow(QueryException::class, 'only an administrator sees when staff last signed in');
    }
});

it('is closed to the citizen site, the worker and the public', function () {
    foreach (['gms_citizen', 'gms_worker', 'gms_report'] as $role) {
        expect($this->asRole($role, null, fn () => $this->isDenied(fn () => DB::select('SELECT * FROM access.staff_last_sign_ins()'))))
            ->toBeTrue("{$role} called it");
    }
    expect((bool) DB::scalar("SELECT has_function_privilege('public', 'access.staff_last_sign_ins()', 'EXECUTE')"))->toBeFalse();
});

it('reads the sign-ins through their own index', function () {
    expect((string) DB::scalar("SELECT indexdef FROM pg_indexes WHERE schemaname = 'audit' AND indexname = 'events_sign_in_idx'"))
        ->toContain('(actor_ref, occurred_at DESC)')
        ->toContain("WHERE (action = 'auth.signed_in'::text)");
});
