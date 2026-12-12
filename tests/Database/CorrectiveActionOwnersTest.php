<?php

use App\Actions\Cases\CorrectiveActions;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| Who may own a corrective action: cases.corrective_action_owners (screen
| C16; issue #516; Q115), run as gms_staff. Synthetic staff and offices
| only.
*/

/** A staff member with one role in force, scoped to one office or to the region (null). */
function caoStaff(string $name, string $role, ?string $office): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** @return array<string, string> id => name, as the staff site reads it */
function caoOwners(StaffUser $by, ?string $office = null): array
{
    DB::statement('SET ROLE gms_staff');
    try {
        return app(CorrectiveActions::class)->owners($by, $office ?? test()->officeA);
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** The exception from $callback, as "Class: message"; '' when it passes. */
function caoThrown(Closure $callback): string
{
    try {
        $callback();
    } catch (Throwable $e) {
        return class_basename($e).': '.$e->getMessage();
    }

    return '';
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cao');
    $this->approver = $this->staff('Approver Cao');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CAO-A', 'Synthetic office A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CAO-B', 'Synthetic office B') RETURNING id");
    $this->supervisor = caoStaff('Supervisor Cao', 'supervisor', $this->officeA);
    DB::insert("INSERT INTO config.root_causes (code, kind, label) VALUES ('cao_late', 'service', 'Synthetic: a late service')");
});

it('is for staff only, and runs with the owner rights it needs', function () {
    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit', 'public'] as $role) {
        expect(DB::scalar("SELECT has_function_privilege(?, 'cases.corrective_action_owners(uuid)', 'EXECUTE')", [$role]))->toBe($role === 'gms_staff', $role);
    }
    expect(DB::scalar("SELECT prosecdef FROM pg_proc WHERE oid = 'cases.corrective_action_owners(uuid)'::regprocedure"))->toBeTrue();
});

it('lists by name exactly the staff an action of the office may be given to', function () {
    $officer = caoStaff('Officer Cao', 'case_officer', $this->officeA);
    $regional = caoStaff('Abebe Regional Cao', 'case_officer', null);
    $triage = caoStaff('Bontu Triage Cao', 'triage_officer', $this->officeA);
    $elsewhere = caoStaff('Elsewhere Cao', 'case_officer', $this->officeB);
    $disabled = caoStaff('Disabled Cao', 'case_officer', $this->officeA);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled->id]);
    $ended = caoStaff('Ended Cao', 'case_officer', $this->officeA);
    DB::update("UPDATE access.role_assignments SET valid_to = now() - interval '1 day', valid_from = now() - interval '2 days' WHERE staff_user_id = ?", [$ended->id]);
    $later = caoStaff('Later Cao', 'case_officer', $this->officeA);
    DB::update("UPDATE access.role_assignments SET valid_from = now() + interval '1 day' WHERE staff_user_id = ?", [$later->id]);
    $noScope = caoStaff('No Scope Cao', 'case_officer', $this->officeA);
    DB::delete('DELETE FROM access.staff_scopes WHERE staff_user_id = ?', [$noScope->id]);

    $expected = [$regional->id => 'Abebe Regional Cao', $triage->id => 'Bontu Triage Cao', $officer->id => 'Officer Cao', $this->supervisor->id => 'Supervisor Cao'];
    expect(caoOwners($this->supervisor))->toBe($expected)
        ->and(array_keys(caoOwners($this->supervisor)))->toBe(array_keys($expected));

    // Every one listed is taken as the owner by cases.open_corrective_action, and no one else is.
    $due = CarbonImmutable::now('Africa/Addis_Ababa')->addDays(30)->toDateString();
    $open = function (StaffUser $owner) use ($due): string {
        DB::statement('SET ROLE gms_staff');
        try {
            return app(CorrectiveActions::class)->open($this->supervisor, $this->officeA, 'cao_late', 'Synthetic: publish the hours', 'Synthetic: publish the opening hours at the counter.', $owner->id, $due);
        } finally {
            DB::statement('RESET ROLE');
        }
    };
    foreach ([$regional, $triage, $officer, $this->supervisor] as $who) {
        expect($open($who))->toBeString();
    }
    foreach ([$elsewhere, $disabled, $ended, $later, $noScope] as $who) {
        expect(caoThrown(fn () => $open($who)))->toBe('InvalidArgumentException: The owner must be active staff who work for that office.', $who->name);
    }
});

it('is for a supervisor or office head of that active office', function () {
    $head = caoStaff('Head Cao', 'office_head', $this->officeA);
    $regionalHead = caoStaff('Regional Head Cao', 'office_head', null);
    $officer = caoStaff('Officer Cao', 'case_officer', $this->officeA);
    $elsewhere = caoStaff('Elsewhere Supervisor Cao', 'supervisor', $this->officeB);
    $closed = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-CAO-C', 'Synthetic office C', false) RETURNING id");

    expect(caoOwners($head))->toHaveKey($head->id)
        ->and(caoOwners($regionalHead, $this->officeB))->toBe([$elsewhere->id => 'Elsewhere Supervisor Cao', $regionalHead->id => 'Regional Head Cao'])
        ->and(caoThrown(fn () => caoOwners($officer)))->toBe('CorrectiveActionRefused: Corrective actions are managed by a supervisor or office head of that office.')
        ->and(caoThrown(fn () => caoOwners($elsewhere)))->toBe('CorrectiveActionRefused: Corrective actions are managed by a supervisor or office head of that office.')
        ->and(caoThrown(fn () => caoOwners($regionalHead, $closed)))->toBe('CorrectiveActionNotFound: No office has that id.')
        ->and(caoThrown(fn () => caoOwners($this->supervisor, '00000000-0000-7000-8000-00000000dead')))->toBe('CorrectiveActionNotFound: No office has that id.')
        ->and(caoThrown(fn () => caoOwners($this->supervisor, 'not-a-uuid')))->toBe('CorrectiveActionNotFound: No office has that id.');
});
