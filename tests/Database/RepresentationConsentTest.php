<?php

use App\Actions\Cases\RecordRepresentationConsent;
use App\Actions\Cases\ShowRepresentation;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The represented person's consent (issue #392; domain-model.md §4.1;
| screen A06; Q155). Synthetic staff and cases only. The cases' lead
| office is A.
*/

const RPC_OFFICE_A = '00000000-0000-7000-8000-0000000039a1';
const RPC_OFFICE_B = '00000000-0000-7000-8000-0000000039b1';

/** A staff member with one role, scoped to one office or to the region (null). */
function rpcStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function rpcCase(string $reference, string $filedBy = 'representative'): string
{
    return (string) DB::scalar(
        'INSERT INTO cases.cases (reference, lead_office_id, filed_by) VALUES (?, ?, ?) RETURNING id',
        [$reference, RPC_OFFICE_A, $filedBy],
    );
}

function rpcRecord(StaffUser $user, ?string $case = null, string $how = 'in_person'): void
{
    (new RecordRepresentationConsent)->handle($user, $case ?? test()->case, $how, '192.0.2.39');
}

/** @return array{consent_recorded_at: ?string, consent_how: ?string}|null */
function rpcShow(StaffUser $user, ?string $case = null): ?array
{
    return test()->asRole('gms_staff', $user->id, fn () => (new ShowRepresentation)->handle($user, $case ?? test()->case));
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function rpcState(string $sql, array $bindings = [], ?string $role = null): string
{
    DB::beginTransaction();
    try {
        if ($role !== null) {
            DB::statement('SET LOCAL ROLE '.$role);
        }
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rpc');
    $this->approver = $this->staff('Approver Rpc');
    foreach ([RPC_OFFICE_A => 'OFF-RPC-A', RPC_OFFICE_B => 'OFF-RPC-B'] as $id => $code) {
        DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, ?, 'Synthetic office')", [$id, $code]);
    }
    $this->case = rpcCase('GMS-2019-003901');
    $this->officer = rpcStaff('Officer Rpc', 'case_officer', RPC_OFFICE_A);
});

it('makes a representation, without consent, for each case a representative files, and none for others', function () {
    $self = rpcCase('GMS-2019-003902', 'self');
    $group = rpcCase('GMS-2019-003903', 'group');

    expect(DB::select('SELECT case_id, consent_recorded_at, consent_how, consent_recorded_by, consent_recorded_role FROM identity.representations'))
        ->toHaveCount(1)
        ->and((array) DB::selectOne('SELECT case_id, consent_recorded_at, consent_how, consent_recorded_by, consent_recorded_role FROM identity.representations'))->toBe([
            'case_id' => $this->case, 'consent_recorded_at' => null, 'consent_how' => null, 'consent_recorded_by' => null, 'consent_recorded_role' => null,
        ])
        ->and(rpcShow($this->officer))->toBe(['consent_recorded_at' => null, 'consent_how' => null])
        ->and(rpcShow($this->officer, $self))->toBeNull()
        ->and(rpcShow($this->officer, $group))->toBeNull();
});

it('records the consent once, with how and by whom, and audits only how', function (string $how) {
    rpcRecord($this->officer, how: $how);

    $row = DB::selectOne('SELECT consent_recorded_at IS NOT NULL AS recorded, consent_how, consent_recorded_by, consent_recorded_role FROM identity.representations WHERE case_id = ?', [$this->case]);
    expect((array) $row)->toBe(['recorded' => true, 'consent_how' => $how, 'consent_recorded_by' => $this->officer->id, 'consent_recorded_role' => 'case_officer'])
        ->and(rpcShow($this->officer)['consent_how'])->toBe($how)
        ->and(rpcShow($this->officer)['consent_recorded_at'])->not->toBeNull();

    $event = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, case_id, subject, data, source_ip::text AS ip FROM audit.events WHERE action = 'representation.consent_recorded'");
    expect((array) $event)->toBe([
        'actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => 'case_officer', 'case_id' => $this->case,
        'subject' => 'identity.representations:'.$this->case, 'data' => '{"how": "'.$how.'"}', 'ip' => '192.0.2.39/32',
    ]);

    expect(fn () => rpcRecord($this->officer, how: 'phone'))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'representation.consent_recorded'"))->toBe(1)
        ->and(DB::scalar('SELECT consent_how FROM identity.representations'))->toBe($how);
})->with(['in_person', 'phone', 'letter']);

it('refuses an unknown way of consenting', function (?string $how) {
    expect(fn () => test()->asRole('gms_staff', $this->officer->id, fn () => DB::statement(
        'SELECT cases.record_representation_consent(?::uuid, ?, NULL)', [$this->case, $how],
    )))->toThrow(QueryException::class, '22023');

    expect(fn () => rpcRecord($this->officer, how: $how ?? 'email'))->toThrow(InvalidArgumentException::class)
        ->and(DB::scalar('SELECT consent_recorded_at FROM identity.representations'))->toBeNull();
})->with(['email', null]);

it('refuses a case a representative did not file', function () {
    $self = rpcCase('GMS-2019-003904', 'self');

    expect(fn () => rpcRecord($this->officer, $self))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM identity.representations'))->toBe(1);
});

it('lets only the staff who handle cases record, on cases they can see', function () {
    $translator = rpcStaff('Translator Rpc', 'translator');
    $elsewhere = rpcStaff('Officer B Rpc', 'case_officer', RPC_OFFICE_B);
    $excluded = rpcStaff('Supervisor Excluded Rpc', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    expect(fn () => test()->asRole('gms_staff', $translator->id, fn () => DB::statement(
        "SELECT cases.record_representation_consent(?::uuid, 'phone', NULL)", [$this->case],
    )))->toThrow(QueryException::class, '42501');

    expect(fn () => rpcRecord($translator))->toThrow(TransitionRefused::class)
        ->and(fn () => rpcRecord($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => rpcRecord($excluded))->toThrow(CaseNotFound::class)
        ->and(fn () => rpcShow($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => rpcShow($excluded))->toThrow(CaseNotFound::class)
        ->and(DB::scalar('SELECT consent_recorded_at FROM identity.representations'))->toBeNull();

    $n = 5;
    foreach (['supervisor', 'office_head', 'triage_officer', 'independent_queue_handler', 'appellate_officer', 'grievance_office_head'] as $role) {
        $case = rpcCase('GMS-2019-0039'.str_pad((string) $n++, 2, '0', STR_PAD_LEFT));
        rpcRecord(rpcStaff("Staff {$role} Rpc", $role), $case);
        expect(DB::scalar('SELECT consent_recorded_role FROM identity.representations WHERE case_id = ?', [$case]))->toBe($role);
    }
});

it('refuses a tombstoned case', function () {
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->case]);

    expect(fn () => rpcRecord($this->officer))->toThrow(CaseNotFound::class);
});

it('never changes a recorded consent or deletes a row, even for the owner', function () {
    expect(rpcState("UPDATE identity.representations SET consent_how = 'phone', consent_recorded_at = now(), consent_recorded_by = ?, consent_recorded_role = 'case_officer' WHERE case_id = ?", [$this->officer->id, $this->case]))->toBe('')
        ->and(rpcState('UPDATE identity.representations SET created_at = now() WHERE case_id = ?', [$this->case]))->toBe('55000')
        ->and(rpcState('DELETE FROM identity.representations WHERE case_id = ?', [$this->case]))->toBe('55000');

    rpcRecord($this->officer);

    expect(rpcState("UPDATE identity.representations SET consent_how = 'phone' WHERE case_id = ?", [$this->case]))->toBe('55000')
        ->and(rpcState('UPDATE identity.representations SET consent_recorded_at = NULL, consent_how = NULL, consent_recorded_by = NULL, consent_recorded_role = NULL WHERE case_id = ?', [$this->case]))->toBe('55000');
});

it('moves no row to another case', function () {
    $other = rpcCase('GMS-2019-003920', 'self');

    expect(rpcState('UPDATE identity.representations SET case_id = ? WHERE case_id = ?', [$other, $this->case]))->toBe('55000');
});

it('keeps a consent whole in the table itself', function () {
    $self = rpcCase('GMS-2019-003921', 'self');
    $insert = 'INSERT INTO identity.representations (case_id, consent_recorded_at, consent_how, consent_recorded_by, consent_recorded_role) VALUES (?, ?, ?, ?, ?)';

    expect(rpcState($insert, [$self, now(), 'phone', $this->officer->id, null]))->toBe('23514')
        ->and(rpcState($insert, [$self, now(), 'phone', null, 'case_officer']))->toBe('23514')
        ->and(rpcState($insert, [$self, now(), null, $this->officer->id, 'case_officer']))->toBe('23514')
        ->and(rpcState($insert, [$self, null, 'phone', null, null]))->toBe('23514')
        ->and(rpcState($insert, [$self, now(), 'email', $this->officer->id, 'case_officer']))->toBe('23514')
        ->and(rpcState($insert, [$self, now(), 'phone', $this->officer->id, 'case_officer']))->toBe('');
});

it('gives no role the table, and the functions only to gms_staff', function () {
    foreach (['gms_staff', 'gms_citizen', 'gms_worker'] as $role) {
        expect(rpcState('SELECT * FROM identity.representations', [], $role))->toBe('42501');
    }

    expect(rpcState("SELECT cases.record_representation_consent(?::uuid, 'phone', NULL)", [$this->case], 'gms_citizen'))->toBe('42501')
        ->and(rpcState('SELECT * FROM cases.case_representation(?::uuid)', [$this->case], 'gms_citizen'))->toBe('42501')
        ->and(rpcState("SELECT cases.record_representation_consent(?::uuid, 'phone', NULL)", [$this->case], 'gms_worker'))->toBe('42501')
        ->and(rpcState('SELECT * FROM cases.case_representation(?::uuid)', [$this->case], 'gms_worker'))->toBe('42501')
        ->and(DB::scalar("SELECT has_function_privilege('public', 'identity.representation_filed()', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'cases.record_representation_consent(uuid, text, inet)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'cases.case_representation(uuid)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT relrowsecurity AND relforcerowsecurity FROM pg_class WHERE oid = 'identity.representations'::regclass"))->toBeTrue();
});
