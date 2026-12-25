<?php

use App\Actions\Cases\ShowIdentifiedFiler;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\FilerContactNotAllowed;
use App\Models\StaffUser;
use App\Support\Crypto\FieldCipher;
use Illuminate\Support\Facades\DB;

/*
| The identified filer, for the assigned officer only (issue #382; domain
| model §4.1; Q150). Synthetic people and numbers only.
*/

const IFV_OFFICE = '00000000-0000-7000-8000-0000000008a1';
const IFV_PHONE = '+251911000601';

/** A staff member with one role, scoped to the region. */
function ifvStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'region', NULL, ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

/** A phone account, with a name if given, as the owner. */
function ifvAccount(?string $name = null): string
{
    $fields = app(FieldCipher::class);

    return (string) DB::scalar(
        "INSERT INTO identity.citizen_accounts (kind, phone_lookup, phone_enc, display_name_enc, preferred_locale)
         VALUES ('phone', ?, ?, ?, 'am') RETURNING id",
        [
            'local:v1:'.bin2hex(random_bytes(32)),
            $fields->encrypt(IFV_PHONE, 'identity.citizen_accounts.phone_enc'),
            $name === null ? null : $fields->encrypt($name, 'identity.citizen_accounts.display_name_enc'),
        ],
    );
}

/** @param array<string, string|null> $columns */
function ifvForce(string $caseId, array $columns): void
{
    // A state the guard on identity changes (#398) forbids: forced here, to
    // show the view still refuses it.
    DB::statement('ALTER TABLE cases.cases DISABLE TRIGGER guard_identity');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET '.implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns))).' WHERE id = ?',
        [...array_values($columns), $caseId],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::statement('ALTER TABLE cases.cases ENABLE TRIGGER guard_identity');
}

/** Gives the case to $officer on a new open assignment, ending any other. */
function ifvAssign(string $caseId, ?StaffUser $officer): void
{
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$caseId]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, CASE WHEN ? THEN clock_timestamp() END)',
        [$caseId, IFV_OFFICE, $officer?->id, $officer !== null],
    );
}

function ifvShow(StaffUser $user, ?string $caseId = null): mixed
{
    return app(ShowIdentifiedFiler::class)->handle($user, $caseId ?? test()->case, '10.20.0.9');
}

function ifvViews(): int
{
    return (int) DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'identified_filer.viewed'");
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ifv');
    $this->approver = $this->staff('Approver Ifv');
    $this->officer = ifvStaff('Officer Ifv', 'case_officer');
    $this->colleague = ifvStaff('Colleague Ifv', 'case_officer');
    $this->supervisor = ifvStaff('Supervisor Ifv', 'supervisor');
    $this->case = $this->case('GMS-2019-000860', null);
    $this->account = ifvAccount('Synthetic Filer Name');
    ifvForce($this->case, ['identity_mode' => 'identified', 'filer_ref' => $this->account, 'state' => 'investigation']);
    ifvAssign($this->case, $this->officer);
});

it('shows the assigned officer the filer\'s number and name, and audits each view without them', function () {
    $filer = ifvShow($this->officer);
    $event = DB::selectOne("SELECT * FROM audit.events WHERE action = 'identified_filer.viewed'");

    expect($filer?->phone)->toBe(IFV_PHONE)
        ->and($filer?->name)->toBe('Synthetic Filer Name')
        ->and($event->actor_kind)->toBe('staff')
        ->and($event->actor_ref)->toBe($this->officer->id)
        ->and($event->actor_role)->toBe('case_officer')
        ->and($event->case_id)->toBe($this->case)
        ->and($event->subject)->toBe('cases.cases:'.$this->case)
        ->and($event->data)->toBe('{}')
        ->and(str_contains((string) json_encode(DB::select('SELECT * FROM audit.events')), IFV_PHONE))->toBeFalse();

    ifvShow($this->officer);
    expect(ifvViews())->toBe(2);
});

it('shows no name the citizen has not given', function () {
    ifvForce($this->case, ['filer_ref' => ifvAccount()]);

    expect(ifvShow($this->officer)?->name)->toBeNull()
        ->and(ifvShow($this->officer)?->phone)->toBe(IFV_PHONE);
});

it('shows the filer to no one but the officer on the open assignment', function () {
    expect(fn () => ifvShow($this->colleague))->toThrow(FilerContactNotAllowed::class)
        ->and(fn () => ifvShow($this->supervisor))->toThrow(FilerContactNotAllowed::class);

    // Handed to the colleague: the first officer's assignment has ended.
    ifvAssign($this->case, $this->colleague);
    expect(fn () => ifvShow($this->officer))->toThrow(FilerContactNotAllowed::class)
        ->and(ifvShow($this->colleague)?->phone)->toBe(IFV_PHONE);

    // Given to an office, with no officer yet.
    ifvAssign($this->case, null);
    expect(fn () => ifvShow($this->colleague))->toThrow(FilerContactNotAllowed::class)
        ->and(ifvViews())->toBe(1);
});

it('shows the filer to the assigned officer only while they act as a case officer', function () {
    // A supervisor named on the assignment still does not act as its officer.
    ifvAssign($this->case, $this->supervisor);

    expect(fn () => ifvShow($this->supervisor))->toThrow(FilerContactNotAllowed::class)
        ->and(ifvViews())->toBe(0);
});

it('says whether an SMS code ever proved the filer\'s number', function () {
    // An account made with a password: the number was typed, and nobody proved it (ADR-0046).
    expect(ifvShow($this->officer)?->phoneProved)->toBeFalse();

    DB::update('UPDATE identity.citizen_accounts SET phone_verified_at = clock_timestamp() WHERE id = ?', [$this->account]);

    $filer = ifvShow($this->officer);
    expect($filer?->phoneProved)->toBeTrue()
        ->and($filer?->phone)->toBe(IFV_PHONE)
        ->and(DB::selectOne("SELECT * FROM audit.events WHERE action = 'identified_filer.viewed' ORDER BY id DESC LIMIT 1")->data)->toBe('{}');
});

it('shows no contact for an account that has no phone number', function () {
    $fayda = (string) DB::scalar(
        "INSERT INTO identity.citizen_accounts (kind, fayda_sub_lookup, fayda_sub_enc, preferred_locale)
         VALUES ('fayda', ?, ?, 'am') RETURNING id",
        ['local:v1:'.bin2hex(random_bytes(32)), app(FieldCipher::class)->encrypt('synthetic-sub-0601', 'identity.citizen_accounts.fayda_sub_enc')],
    );
    ifvForce($this->case, ['filer_ref' => $fayda]);

    expect(ifvShow($this->officer))->toBeNull();
});

it('never shows the filer to an excluded official, even one assigned', function () {
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->officer->id]);

    expect(fn () => ifvShow($this->officer))->toThrow(CaseNotFound::class)
        ->and(ifvViews())->toBe(0);
});

it('shows the officer\'s role only while they hold it', function () {
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->officer->id]);

    expect(fn () => ifvShow($this->officer))->toThrow(FilerContactNotAllowed::class);
});

it('gives nothing for a case that is not identified, and audits nothing', function (string $mode) {
    ifvForce($this->case, ['identity_mode' => $mode, 'filer_ref' => $mode === 'anonymous' ? null : $this->account]);

    expect(ifvShow($this->officer))->toBeNull()
        ->and(ifvShow($this->colleague))->toBeNull()
        ->and(ifvViews())->toBe(0);
})->with(['anonymous', 'confidential']);

it('knows no case it cannot find', function () {
    expect(fn () => ifvShow($this->officer, '00000000-0000-7000-8000-000000000999'))->toThrow(CaseNotFound::class);
});

it('lets only the staff site call it, and only with a signed-in staff member', function () {
    expect($this->asRole('gms_staff', null, fn () => $this->isDenied(
        fn () => DB::select('SELECT * FROM cases.identified_filer(?::uuid, NULL)', [$this->case])
    )))->toBeTrue()
        ->and($this->asRole('gms_citizen', null, fn () => $this->isDenied(
            fn () => DB::select('SELECT * FROM cases.identified_filer(?::uuid, NULL)', [$this->case])
        )))->toBeTrue()
        ->and($this->asRole('gms_worker', null, fn () => $this->isDenied(
            fn () => DB::select('SELECT * FROM cases.identified_filer(?::uuid, NULL)', [$this->case])
        )))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'cases.identified_filer(uuid, inet)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('gms_staff', 'cases.identified_filer(uuid, inet)', 'EXECUTE')"))->toBeTrue();
});
