<?php

use App\Actions\Cases\AddReportedParty;
use App\Actions\Cases\CheckExclusions;
use App\Actions\Cases\ClearConflict;
use App\Actions\Cases\DeclareConflict;
use App\Actions\Cases\ListReportedParties;
use App\Actions\Cases\RemoveReportedParty;
use App\Actions\Cases\SplitCase;
use App\Actions\Cases\TransitionCase;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Reported parties and the exclusions they drive (issue #226;
| domain-model.md §5; Q35; Q81). Synthetic directory, staff and cases
| only. Office A has a head, a manager under the head, and two clerks
| under the manager; each holds a staff account scoped to office A.
*/

/** A member of staff with $role, scoped to one office, or to the region (null). */
function rptStaff(string $name, string $role, ?string $office): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function rptOffice(string $code): string
{
    return (string) DB::scalar('INSERT INTO directory.offices (code, name) VALUES (?, ?) RETURNING id', [$code, 'Synthetic office '.$code]);
}

function rptPosition(string $office, string $code, int $rank, ?string $parent = null): string
{
    $unit = DB::scalar('SELECT id FROM directory.units WHERE office_id = ?', [$office])
        ?? DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-1', 'Synthetic unit') RETURNING id", [$office]);

    return (string) DB::scalar(
        "INSERT INTO directory.positions (unit_id, code, title, rank, parent_position_id) VALUES (?, ?, 'Synthetic post', ?, ?) RETURNING id",
        [$unit, $code, $rank, $parent],
    );
}

function rptOfficial(string $position, string $name, ?StaffUser $staff = null): string
{
    return (string) DB::scalar(
        'INSERT INTO directory.officials (position_id, display_name, staff_user_id) VALUES (?, ?, ?) RETURNING id',
        [$position, $name, $staff?->id],
    );
}

function rptAdd(StaffUser $user, ?string $official, ?string $office = null, ?string $case = null): string
{
    return app(AddReportedParty::class)->handle($user, $case ?? test()->case, $office ?? test()->office, $official, '192.0.2.95');
}

function rptStepUp(StaffUser $user, ?string $case = null): void
{
    StaffContext::run($user->id, fn () => DB::select("SELECT access.record_step_up('case.party_remove', ?::uuid)", [$case ?? test()->case]));
}

function rptRemove(StaffUser $user, string $party, string $reason = 'Named in error: another office.'): void
{
    app(RemoveReportedParty::class)->handle($user, $party, $reason, '192.0.2.96');
}

/**
 * The case's exclusions, as "name:source", sorted.
 *
 * @return list<string>
 */
function rptExcluded(?string $case = null): array
{
    return array_map(fn (object $r): string => $r->name.':'.$r->source, DB::select(
        'SELECT s.name, e.source FROM cases.case_exclusions e JOIN access.staff_users s ON s.id = e.staff_id
         WHERE e.case_id = ? ORDER BY s.name, e.source',
        [$case ?? test()->case],
    ));
}

function rptSees(StaffUser $user, ?string $case = null): bool
{
    return test()->asRole('gms_staff', $user->id, fn () => (bool) DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?', [$case ?? test()->case]));
}

/** @return list<array<string, mixed>> */
function rptList(StaffUser $user, ?string $case = null): array
{
    return test()->asRole('gms_staff', $user->id, fn () => app(ListReportedParties::class)->handle($user, $case ?? test()->case));
}

/** Move a case to a state, as the state machine would. */
function rptMove(string $case, string $state): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = now(), closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $state === 'closed' ? 'resolved' : null, $state === 'closed' ? now() : null, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

function rptTombstone(string $case): void
{
    rptMove($case, 'closed');
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$case]);
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function rptState(string $sql, array $bindings = [], ?string $role = null): string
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
    $this->granter = $this->staff('Granter Rpt');
    $this->approver = $this->staff('Approver Rpt');
    $this->office = rptOffice('OFF-RPT-A');
    $this->otherOffice = rptOffice('OFF-RPT-B');
    $this->case = $this->case('HR-2026-RPT01', $this->office);

    $this->head = rptStaff('Head Rpt', 'case_officer', $this->office);
    $this->manager = rptStaff('Manager Rpt', 'case_officer', $this->office);
    $this->clerk = rptStaff('Clerk Rpt', 'case_officer', $this->office);
    $this->clerk2 = rptStaff('Clerk Two Rpt', 'case_officer', $this->office);
    $this->headPost = rptPosition($this->office, 'P-HEAD', 10);
    $this->managerPost = rptPosition($this->office, 'P-MGR', 7, $this->headPost);
    $this->clerkPost = rptPosition($this->office, 'P-CLK', 3, $this->managerPost);
    $this->headOfficial = rptOfficial($this->headPost, 'Synthetic Head', $this->head);
    $this->managerOfficial = rptOfficial($this->managerPost, 'Synthetic Manager', $this->manager);
    $this->clerkOfficial = rptOfficial($this->clerkPost, 'Synthetic Clerk', $this->clerk);
    $this->clerk2Official = rptOfficial($this->clerkPost, 'Synthetic Clerk Two', $this->clerk2);

    $this->triage = rptStaff('Triage Rpt', 'triage_officer', null);
    $this->supervisor = rptStaff('Supervisor Rpt', 'supervisor', null);
});

it('excludes the named official and their line manager at once, lists the party and audits it without names', function () {
    expect(rptSees($this->clerk))->toBeTrue()
        ->and(rptSees($this->manager))->toBeTrue();

    $id = rptAdd($this->triage, $this->clerkOfficial);

    expect(rptExcluded())->toBe(['Clerk Rpt:reported_official', 'Manager Rpt:line_manager'])
        ->and(rptSees($this->clerk))->toBeFalse()
        ->and(rptSees($this->manager))->toBeFalse()
        ->and(rptSees($this->head))->toBeTrue()
        ->and(rptSees($this->clerk2))->toBeTrue()
        ->and(rptSees($this->triage))->toBeTrue()
        ->and(DB::select("SELECT actor_kind, actor_ref, actor_role, case_id, subject, data, host(source_ip) AS ip FROM audit.events WHERE action LIKE 'case.party%'"))
        ->toEqual([(object) ['actor_kind' => 'staff', 'actor_ref' => $this->triage->id, 'actor_role' => 'triage_officer', 'case_id' => $this->case,
            'subject' => 'cases.case_parties:'.$id, 'data' => '{}', 'ip' => '192.0.2.95']]);

    $list = rptList($this->head);
    expect($list)->toHaveCount(1)
        ->and($list[0])->toMatchArray([
            'id' => $id, 'office_id' => $this->office, 'office_name' => 'Synthetic office OFF-RPT-A', 'official_id' => $this->clerkOfficial,
            'official_name' => 'Synthetic Clerk', 'is_unknown_official' => false, 'added_by' => $this->triage->id,
            'added_by_name' => 'Triage Rpt', 'added_role' => 'triage_officer',
        ])
        ->and(array_keys($list[0]))->toBe(['id', 'office_id', 'office_name', 'official_id', 'official_name', 'is_unknown_official', 'added_by', 'added_by_name', 'added_by_citizen', 'added_role', 'added_at', 'hint'])
        ->and(fn () => rptList($this->clerk))->toThrow(CaseNotFound::class);
});

it('excludes nobody for an unknown official, and names one unknown official per office', function () {
    $id = rptAdd($this->triage, null);

    expect(rptExcluded())->toBe([])
        ->and(rptList($this->triage)[0])->toMatchArray(['id' => $id, 'official_id' => null, 'official_name' => null, 'is_unknown_official' => true])
        ->and(fn () => rptAdd($this->triage, null))->toThrow(TransitionNotAllowed::class);

    rptAdd($this->triage, null, $this->otherOffice);
    rptAdd($this->triage, $this->clerkOfficial);
    expect(array_column(rptList($this->triage), 'office_id'))->toBe([$this->office, $this->otherOffice, $this->office])
        ->and(fn () => rptAdd($this->triage, $this->clerkOfficial))->toThrow(TransitionNotAllowed::class);
});

it('still excludes the line manager of an official with no staff account, and the official once linked', function () {
    $loose = rptOfficial($this->clerkPost, 'Synthetic Clerk Three');
    rptAdd($this->triage, $loose);
    expect(rptExcluded())->toBe(['Manager Rpt:line_manager']);

    $clerk3 = rptStaff('Clerk Three Rpt', 'case_officer', $this->office);
    DB::update('UPDATE directory.officials SET staff_user_id = ? WHERE id = ?', [$clerk3->id, $loose]);
    expect(rptExcluded())->toBe(['Clerk Three Rpt:reported_official', 'Manager Rpt:line_manager'])
        ->and(rptSees($clerk3))->toBeFalse();
});

it('follows the directory when an official moves, a post changes line manager, or a manager is added', function () {
    rptAdd($this->triage, $this->clerkOfficial);
    $created = DB::scalar("SELECT created_at FROM cases.case_exclusions WHERE source = 'reported_official'");

    // The clerk moves to a post directly under the head.
    $deputyPost = rptPosition($this->office, 'P-DEP', 6, $this->headPost);
    DB::update('UPDATE directory.officials SET position_id = ? WHERE id = ?', [$deputyPost, $this->clerkOfficial]);
    expect(rptExcluded())->toBe(['Clerk Rpt:reported_official', 'Head Rpt:line_manager'])
        ->and(rptSees($this->manager))->toBeTrue()
        ->and(DB::scalar("SELECT created_at FROM cases.case_exclusions WHERE source = 'reported_official'"))->toBe($created);

    // The deputy post now reports to the manager.
    DB::update('UPDATE directory.positions SET parent_position_id = ? WHERE id = ?', [$this->managerPost, $deputyPost]);
    expect(rptExcluded())->toBe(['Clerk Rpt:reported_official', 'Manager Rpt:line_manager']);

    // A second official takes up the manager's post.
    $acting = rptStaff('Acting Manager Rpt', 'case_officer', $this->office);
    rptOfficial($this->managerPost, 'Synthetic Acting Manager', $acting);
    expect(rptExcluded())->toBe(['Acting Manager Rpt:line_manager', 'Clerk Rpt:reported_official', 'Manager Rpt:line_manager']);
});

it('keeps each case to its own parties when another case is refreshed', function () {
    $other = $this->case('HR-2026-RPT05', $this->office);
    rptAdd($this->triage, $this->clerkOfficial);
    rptAdd($this->triage, $this->headOfficial, case: $other);

    expect(rptExcluded())->toBe(['Clerk Rpt:reported_official', 'Manager Rpt:line_manager'])
        ->and(rptExcluded($other))->toBe(['Head Rpt:reported_official']);

    // A directory change refreshes both; each keeps only its own.
    DB::update('UPDATE directory.officials SET position_id = position_id WHERE id = ?', [$this->clerk2Official]);
    rptAdd($this->triage, null, $this->otherOffice);
    expect(rptExcluded())->toBe(['Clerk Rpt:reported_official', 'Manager Rpt:line_manager'])
        ->and(rptExcluded($other))->toBe(['Head Rpt:reported_official'])
        ->and(rptSees($this->manager, $other))->toBeTrue();
});

it('drops a line-manager exclusion of a person who stays excluded as a named official', function () {
    rptAdd($this->triage, $this->managerOfficial);
    $clerkParty = rptAdd($this->triage, $this->clerkOfficial);
    expect(rptExcluded())->toBe(['Clerk Rpt:reported_official', 'Head Rpt:line_manager', 'Manager Rpt:line_manager', 'Manager Rpt:reported_official']);

    rptStepUp($this->supervisor);
    rptRemove($this->supervisor, $clerkParty);
    expect(rptExcluded())->toBe(['Head Rpt:line_manager', 'Manager Rpt:reported_official']);
});

it('leaves declaration and manual exclusions alone, and other cases too', function () {
    $other = $this->case('HR-2026-RPT02', $this->office);
    app(DeclareConflict::class)->handle($this->clerk, $this->case, 'The complainant is my neighbour.');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual'), (?, ?, 'manual')",
        [$this->case, $this->head->id, $other, $this->clerk2->id]);

    $id = rptAdd($this->triage, $this->clerkOfficial);
    expect(rptExcluded())->toBe(['Clerk Rpt:declaration', 'Clerk Rpt:reported_official', 'Head Rpt:manual', 'Manager Rpt:line_manager']);

    rptStepUp($this->supervisor);
    rptRemove($this->supervisor, $id);
    expect(rptExcluded())->toBe(['Clerk Rpt:declaration', 'Head Rpt:manual'])
        ->and(rptExcluded($other))->toBe(['Clerk Two Rpt:manual']);
});

it('lets a supervisor remove a party with a reason and a step-up, so the official may see the case again', function () {
    $clerkParty = rptAdd($this->triage, $this->clerkOfficial);
    rptAdd($this->triage, $this->clerk2Official);

    expect(fn () => rptRemove($this->supervisor, $clerkParty))->toThrow(StepUpRequired::class)
        ->and(rptSees($this->clerk))->toBeFalse();

    rptStepUp($this->supervisor);
    rptRemove($this->supervisor, $clerkParty, " Named in error: another office.\n");

    // The manager stays excluded: they are also the second clerk's line manager.
    expect(rptExcluded())->toBe(['Clerk Two Rpt:reported_official', 'Manager Rpt:line_manager'])
        ->and(rptSees($this->clerk))->toBeTrue()
        ->and(DB::selectOne('SELECT removed_by, remove_reason FROM cases.case_parties WHERE id = ?', [$clerkParty]))
        ->toEqual((object) ['removed_by' => $this->supervisor->id, 'remove_reason' => 'Named in error: another office.'])
        ->and(DB::select("SELECT actor_role, case_id, subject, data FROM audit.events WHERE action = 'case.party_removed'"))
        ->toEqual([(object) ['actor_role' => 'supervisor', 'case_id' => $this->case, 'subject' => 'cases.case_parties:'.$clerkParty, 'data' => '{}']])
        ->and(array_column(rptList($this->triage), 'official_id'))->toBe([$this->clerk2Official]);

    // Removed, the official may be named again.
    rptAdd($this->triage, $this->clerkOfficial);
    expect(rptSees($this->clerk))->toBeFalse();
});

it('spends only a step-up for this case and action', function () {
    $id = rptAdd($this->triage, $this->clerkOfficial);
    $other = $this->case('HR-2026-RPT03', $this->office);
    rptStepUp($this->supervisor, $other);
    StaffContext::run($this->supervisor->id, fn () => DB::select("SELECT access.record_step_up('conflict.clear', ?::uuid)", [$this->case]));

    expect(fn () => rptRemove($this->supervisor, $id))->toThrow(StepUpRequired::class)
        ->and(DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE used_at IS NOT NULL'))->toBe(0)
        ->and(rptSees($this->clerk))->toBeFalse();
});

it('lets triage, the officer and their seniors add, and only a supervisor or above remove', function () {
    $translator = rptStaff('Translator Rpt', 'translator', null);
    expect(fn () => rptAdd($translator, $this->clerkOfficial))->toThrow(TransitionRefused::class)
        ->and(rptExcluded())->toBe([]);

    $parties = [];
    foreach (['triage_officer', 'case_officer', 'independent_queue_handler', 'supervisor', 'office_head', 'grievance_office_head'] as $n => $role) {
        $office = rptOffice('OFF-RPT-R'.$n);
        $party = rptAdd(rptStaff("Adder {$role}", $role, null), null, $office);
        expect(DB::scalar('SELECT added_role FROM cases.case_parties WHERE id = ?', [$party]))->toBe($role);
        $parties[] = $party;
    }

    foreach ([$this->triage, rptStaff('Officer Rpt', 'case_officer', null), $translator] as $person) {
        rptStepUp($person);
        expect(fn () => rptRemove($person, $parties[0]))->toThrow(TransitionRefused::class);
    }
    expect(DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE used_at IS NOT NULL'))->toBe(0);

    foreach (['supervisor', 'office_head', 'grievance_office_head'] as $n => $role) {
        $person = rptStaff("Remover {$role}", $role, null);
        rptStepUp($person);
        rptRemove($person, $parties[$n]);
        expect(DB::scalar('SELECT removed_at IS NOT NULL FROM cases.case_parties WHERE id = ?', [$parties[$n]]))->toBeTrue()
            ->and(DB::scalar("SELECT actor_role FROM audit.events WHERE action = 'case.party_removed' AND subject = ?", ['cases.case_parties:'.$parties[$n]]))->toBe($role);
    }
});

it('records the most specific role of a person who holds two', function () {
    $both = rptStaff('Triage And Officer Rpt', 'triage_officer', null);
    $senior = rptStaff('Supervisor And Head Rpt', 'office_head', null);
    foreach ([[$both, 'case_officer'], [$senior, 'supervisor']] as [$person, $role]) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'region', NULL, ?, ?)",
            [$person->id, $role, test()->granter, test()->approver],
        );
    }

    $id = rptAdd($both, null);
    rptStepUp($senior);
    rptRemove($senior, $id);
    expect(DB::scalar('SELECT added_role FROM cases.case_parties WHERE id = ?', [$id]))->toBe('triage_officer')
        ->and(DB::scalar("SELECT actor_role FROM audit.events WHERE action = 'case.party_removed'"))->toBe('supervisor');
});

it('works only on a case the person can see, never a tombstoned one', function () {
    $elsewhere = rptStaff('Officer Elsewhere Rpt', 'case_officer', $this->otherOffice);
    expect(fn () => rptAdd($elsewhere, $this->clerkOfficial))->toThrow(CaseNotFound::class)
        ->and(fn () => rptAdd($this->triage, null, case: '00000000-0000-7000-8000-000000000000'))->toThrow(CaseNotFound::class)
        ->and(fn () => rptRemove($this->supervisor, '00000000-0000-7000-8000-000000000000'))->toThrow(CaseNotFound::class);

    // The person adding is excluded too when they name themselves, and can no longer remove it.
    $selfSupervisor = rptStaff('Supervisor Self Rpt', 'supervisor', $this->office);
    $selfOfficial = rptOfficial(rptPosition($this->office, 'P-SUP', 8, $this->headPost), 'Synthetic Supervisor', $selfSupervisor);
    $id = rptAdd($selfSupervisor, $selfOfficial);
    rptStepUp($selfSupervisor);
    expect(rptSees($selfSupervisor))->toBeFalse()
        ->and(fn () => rptRemove($selfSupervisor, $id))->toThrow(CaseNotFound::class);

    rptTombstone($this->case);
    rptStepUp($this->supervisor);
    expect(fn () => rptAdd($this->triage, null))->toThrow(CaseNotFound::class)
        ->and(fn () => rptRemove($this->supervisor, $id))->toThrow(CaseNotFound::class);
});

it('names a party in any state, closed included', function (string $state) {
    rptMove($this->case, $state);
    $id = rptAdd($this->triage, $this->clerkOfficial);
    rptStepUp($this->supervisor);
    rptRemove($this->supervisor, $id);

    expect(DB::scalar('SELECT count(*) FROM cases.case_parties'))->toBe(1);
})->with(['registered', 'triage', 'assigned', 'investigation', 'on_hold', 'resolved', 'closed']);

it('needs a known office, and an official who is in that office', function () {
    $otherPost = rptPosition($this->otherOffice, 'P-OTH', 3);
    $outsider = rptOfficial($otherPost, 'Synthetic Outsider');

    expect(fn () => rptAdd($this->triage, $outsider))->toThrow(InvalidArgumentException::class)
        ->and(fn () => rptAdd($this->triage, null, '00000000-0000-7000-8000-000000000000'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => rptAdd($this->triage, '00000000-0000-7000-8000-000000000000'))->toThrow(InvalidArgumentException::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.case_parties'))->toBe(0);

    rptAdd($this->triage, $outsider, $this->otherOffice);
    expect(rptExcluded())->toBe([]);

    $code = test()->asRole('gms_staff', $this->triage->id, function () {
        try {
            DB::select('SELECT cases.add_party(?::uuid, NULL, NULL, NULL)', [$this->case]);

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    });
    expect($code)->toBe('22023');
});

it('refuses to remove a party twice, before asking for a reason or a step-up', function () {
    $id = rptAdd($this->triage, $this->clerkOfficial);
    rptStepUp($this->supervisor);
    rptRemove($this->supervisor, $id);

    expect(fn () => rptRemove($this->supervisor, $id))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => rptRemove($this->supervisor, $id, '  '))->toThrow(TransitionNotAllowed::class);
});

it('needs a reason of 1 to 1000 characters, checked before the step-up is spent', function (string $reason) {
    $id = rptAdd($this->triage, $this->clerkOfficial);
    rptStepUp($this->supervisor);

    expect(fn () => rptRemove($this->supervisor, $id, $reason))->toThrow(InvalidArgumentException::class)
        ->and(DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE used_at IS NOT NULL'))->toBe(0)
        ->and(rptSees($this->clerk))->toBeFalse();
})->with([
    'blank' => [" \t\r\n"],
    'too long' => [str_repeat('a', 1001)],
]);

it('takes a reason of exactly 1 or 1000 characters', function () {
    $a = rptAdd($this->triage, $this->clerkOfficial);
    $b = rptAdd($this->triage, $this->clerk2Official);
    rptStepUp($this->supervisor);
    rptRemove($this->supervisor, $a, ' x ');
    rptStepUp($this->supervisor);
    rptRemove($this->supervisor, $b, str_repeat('ሀ', 1000));

    expect(DB::select('SELECT remove_reason AS r, char_length(remove_reason) AS n FROM cases.case_parties ORDER BY added_at, id'))
        ->toEqual([(object) ['r' => 'x', 'n' => 1], (object) ['r' => str_repeat('ሀ', 1000), 'n' => 1000]]);
});

it('never deletes a party or changes it, except to remove it once', function () {
    $id = rptAdd($this->triage, $this->clerkOfficial);

    expect(rptState('DELETE FROM cases.case_parties WHERE id = ?', [$id]))->toBe('55000')
        ->and(rptState('UPDATE cases.case_parties SET id = gen_random_uuid() WHERE id = ?', [$id]))->toBe('55000')
        ->and(rptState('UPDATE cases.case_parties SET case_id = ? WHERE id = ?', [$this->case('HR-2026-RPT04', $this->office), $id]))->toBe('55000')
        ->and(rptState('UPDATE cases.case_parties SET office_id = ? WHERE id = ?', [$this->otherOffice, $id]))->toBe('55000')
        ->and(rptState('UPDATE cases.case_parties SET official_id = ? WHERE id = ?', [$this->clerk2Official, $id]))->toBe('55000')
        ->and(rptState('UPDATE cases.case_parties SET added_by = ? WHERE id = ?', [$this->supervisor->id, $id]))->toBe('55000')
        ->and(rptState("UPDATE cases.case_parties SET added_role = 'supervisor' WHERE id = ?", [$id]))->toBe('55000')
        ->and(rptState('UPDATE cases.case_parties SET added_at = now() WHERE id = ?', [$id]))->toBe('55000')
        ->and(rptState('UPDATE cases.case_parties SET is_unknown_official = true WHERE id = ?', [$id]))->toBe('428C9');

    rptStepUp($this->supervisor);
    rptRemove($this->supervisor, $id);
    expect(rptState("UPDATE cases.case_parties SET remove_reason = 'Changed.' WHERE id = ?", [$id]))->toBe('55000');
});

it('keeps each row whole in the table itself', function () {
    $insert = 'INSERT INTO cases.case_parties (case_id, office_id, official_id, added_by, added_role, removed_by, removed_at, remove_reason)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?)';
    $later = now()->addMinute()->toIso8601String();
    $row = fn (array $over = []): array => array_values(array_replace(
        ['case' => $this->case, 'office' => $this->office, 'official' => $this->clerkOfficial, 'by' => $this->triage->id, 'role' => 'triage_officer',
            'removed_by' => $this->supervisor->id, 'removed_at' => $later, 'reason' => 'Named in error.'],
        $over,
    ));
    $open = ['removed_by' => null, 'removed_at' => null, 'reason' => null];

    expect(rptState($insert, $row(['reason' => ' '])))->toBe('23514')
        ->and(rptState($insert, $row(['reason' => str_repeat('a', 1001)])))->toBe('23514')
        ->and(rptState($insert, $row(['removed_by' => null])))->toBe('23514')
        ->and(rptState($insert, $row(['removed_at' => null])))->toBe('23514')
        ->and(rptState($insert, $row(['reason' => null])))->toBe('23514')
        ->and(rptState($insert, $row(['removed_at' => now()->subDay()->toIso8601String()])))->toBe('23514')
        ->and(rptState($insert, $row()))->toBe('')
        ->and(rptState($insert, $row($open)))->toBe('');

    // One open party per official, and one open unknown official per office, even past the functions.
    rptAdd($this->triage, $this->clerkOfficial);
    rptAdd($this->triage, null);
    expect(rptState($insert, $row($open)))->toBe('23505')
        ->and(rptState($insert, $row(['official' => null] + $open)))->toBe('23505')
        ->and(rptState($insert, $row(['official' => null, 'office' => $this->otherOffice] + $open)))->toBe('')
        ->and(rptState($insert, $row(['official' => $this->clerk2Official] + $open)))->toBe('');
});

it('shows parties only to staff who see the case, and to no other role', function () {
    rptAdd($this->triage, null);
    $elsewhere = rptStaff('Officer Elsewhere Rpt', 'case_officer', $this->otherOffice);
    $count = fn (StaffUser $user): int => test()->asRole('gms_staff', $user->id, fn () => (int) DB::scalar('SELECT count(*) FROM cases.case_parties'));

    expect($count($this->clerk))->toBe(1)
        ->and($count($elsewhere))->toBe(0)
        ->and(fn () => rptList($elsewhere))->toThrow(CaseNotFound::class);

    foreach (['gms_citizen', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
        expect(rptState('SELECT * FROM cases.case_parties', role: $role))->toBe('42501')
            ->and(rptState('SELECT cases.add_party(?::uuid, ?::uuid, NULL, NULL)', [$this->case, $this->office], $role))->toBe('42501')
            ->and(rptState("SELECT cases.remove_party(?::uuid, 'x', NULL)", [$this->case], $role))->toBe('42501');
    }

    expect(rptState("INSERT INTO cases.case_parties (case_id, office_id, added_by, added_role) VALUES (?, ?, ?, 'triage_officer')",
        [$this->case, $this->otherOffice, $this->triage->id], 'gms_staff'))->toBe('42501')
        ->and(rptState('SELECT cases.refresh_exclusions(?::uuid)', [$this->case], 'gms_staff'))->toBe('42501')
        ->and(rptState('SELECT cases.refresh_exclusions_after_directory_change()', role: 'gms_staff'))->toBe('42501')
        ->and(DB::scalar("SELECT has_function_privilege('gms_staff', 'cases.add_party(uuid, uuid, uuid, inet)', 'EXECUTE')"))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('gms_staff', 'cases.remove_party(uuid, text, inet)', 'EXECUTE')"))->toBeTrue()
        ->and(DB::scalar("SELECT relforcerowsecurity FROM pg_class WHERE oid = 'cases.case_parties'::regclass"))->toBeTrue()
        ->and(array_map(fn (object $r): string => $r->grantee.':'.$r->privilege_type, DB::select(
            "SELECT grantee, privilege_type FROM information_schema.role_table_grants
             WHERE table_schema = 'cases' AND table_name = 'case_parties' AND grantee <> 'gms_owner' ORDER BY grantee, privilege_type"
        )))->toBe(['gms_staff:SELECT']);
});

/** A case split off $case by the supervisor, as cases.split_case makes it. */
function rptSplit(string $case): string
{
    $category = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('rpt_split', 'Synthetic split') RETURNING id");

    return app(SplitCase::class)->handle(test()->supervisor, $case, [$category], 'Two separate issues.', '192.0.2.97')[0];
}

/** A retaliation follow-up of $case, with the exclusions cases.answer_retaliation_checkin copies at that moment. */
function rptFollowUp(string $case, string $reference): string
{
    $id = test()->case($reference, null, 'senior_official');
    DB::insert(
        "INSERT INTO cases.retaliation_checkins (case_id, after_days, due_on, chosen_at, asked_at, answered_at, answer, follow_up_case_id)
         VALUES (?, 30, current_date, now(), now(), now(), 'yes', ?)",
        [$case, $id],
    );
    DB::insert('INSERT INTO cases.case_exclusions (case_id, staff_id, source) SELECT ?, staff_id, source FROM cases.case_exclusions WHERE case_id = ?', [$id, $case]);

    return $id;
}

it('keeps a split part and a retaliation follow-up excluded as their original is, through every later change (threat model §6.8; Q188)', function () {
    $party = rptAdd($this->triage, $this->clerkOfficial);
    $part = rptSplit($this->case);
    $followUp = rptFollowUp($this->case, 'HR-2026-RPT10');
    $later = rptFollowUp($part, 'HR-2026-RPT11');
    $all = fn (): array => [rptExcluded(), rptExcluded($part), rptExcluded($followUp), rptExcluded($later)];
    $same = fn (array $rows): array => [$rows, $rows, $rows, $rows];

    expect($all())->toBe($same(['Clerk Rpt:reported_official', 'Manager Rpt:line_manager']));

    // The clerk's post now reports to the head: every descendant follows.
    DB::update('UPDATE directory.positions SET parent_position_id = ? WHERE id = ?', [$this->headPost, $this->clerkPost]);
    expect($all())->toBe($same(['Clerk Rpt:reported_official', 'Head Rpt:line_manager']));

    // A party named on the part adds to what it inherits, and keeps it.
    rptAdd($this->triage, $this->clerk2Official, case: $part);
    expect(rptExcluded($part))->toBe(['Clerk Rpt:reported_official', 'Clerk Two Rpt:reported_official', 'Head Rpt:line_manager'])
        ->and(rptExcluded($later))->toBe(['Clerk Rpt:reported_official', 'Clerk Two Rpt:reported_official', 'Head Rpt:line_manager'])
        ->and(rptExcluded())->toBe(['Clerk Rpt:reported_official', 'Head Rpt:line_manager'])
        ->and(rptExcluded($followUp))->toBe(['Clerk Rpt:reported_official', 'Head Rpt:line_manager']);

    // A conflict declared on the original reaches its descendants at once, and its clearing too.
    $declaration = app(DeclareConflict::class)->handle($this->manager, $this->case, 'The complainant is my cousin.');
    expect($all())->toBe([
        ['Clerk Rpt:reported_official', 'Head Rpt:line_manager', 'Manager Rpt:declaration'],
        ['Clerk Rpt:reported_official', 'Clerk Two Rpt:reported_official', 'Head Rpt:line_manager', 'Manager Rpt:declaration'],
        ['Clerk Rpt:reported_official', 'Head Rpt:line_manager', 'Manager Rpt:declaration'],
        ['Clerk Rpt:reported_official', 'Clerk Two Rpt:reported_official', 'Head Rpt:line_manager', 'Manager Rpt:declaration'],
    ]);
    StaffContext::run($this->supervisor->id, fn () => DB::select("SELECT access.record_step_up('conflict.clear', ?::uuid)", [$this->case]));
    app(ClearConflict::class)->handle($this->supervisor, $declaration, 'Not related after all.');
    expect(rptExcluded($followUp))->toBe(['Clerk Rpt:reported_official', 'Head Rpt:line_manager']);

    // Removing the original's party lifts it from the descendants; the part keeps its own.
    rptStepUp($this->supervisor);
    rptRemove($this->supervisor, $party);
    expect($all())->toBe([[], ['Clerk Two Rpt:reported_official', 'Head Rpt:line_manager'], [], ['Clerk Two Rpt:reported_official', 'Head Rpt:line_manager']]);
});

it('repairs drift each night, records the run and audits each repaired case by counts only (threat model §6.8 and §11 item 6)', function () {
    $other = $this->case('HR-2026-RPT12', $this->office);
    rptAdd($this->triage, $this->clerkOfficial);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$other, $this->clerk2->id]);
    $created = DB::scalar("SELECT created_at FROM cases.case_exclusions WHERE case_id = ? AND source = 'reported_official'", [$this->case]);
    $cases = (int) DB::scalar('SELECT count(*) FROM cases.cases');

    // No drift: nothing repaired, nothing audited, the run still recorded.
    expect(app(CheckExclusions::class)->handle())->toBe(['cases_checked' => $cases, 'cases_repaired' => 0, 'missing' => 0, 'extra' => 0]);

    // A row lost on one case and a stale row on another.
    DB::delete("DELETE FROM cases.case_exclusions WHERE case_id = ? AND source = 'line_manager'", [$this->case]);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'reported_official'), (?, ?, 'declaration')",
        [$other, $this->head->id, $other, $this->manager->id]);
    $before = (int) DB::scalar('SELECT count(*) FROM audit.events');

    expect(app(CheckExclusions::class)->handle())->toBe(['cases_checked' => $cases, 'cases_repaired' => 2, 'missing' => 1, 'extra' => 2])
        ->and(rptExcluded())->toBe(['Clerk Rpt:reported_official', 'Manager Rpt:line_manager'])
        ->and(rptExcluded($other))->toBe(['Clerk Two Rpt:manual'])
        ->and(DB::scalar("SELECT created_at FROM cases.case_exclusions WHERE case_id = ? AND source = 'reported_official'", [$this->case]))->toBe($created)
        ->and((int) DB::scalar('SELECT count(*) FROM audit.events'))->toBe($before + 2)
        ->and(DB::select("SELECT actor_kind, actor_ref, actor_role, case_id, data, source_ip FROM audit.events WHERE action = 'case.exclusions_repaired' AND subject IN (?, ?) ORDER BY subject = ? DESC",
            ['cases.cases:'.$this->case, 'cases.cases:'.$other, 'cases.cases:'.$this->case]))
        ->toEqual([
            (object) ['actor_kind' => 'system', 'actor_ref' => null, 'actor_role' => null, 'case_id' => null, 'data' => '{"extra": 0, "missing": 1}', 'source_ip' => null],
            (object) ['actor_kind' => 'system', 'actor_ref' => null, 'actor_role' => null, 'case_id' => null, 'data' => '{"extra": 2, "missing": 0}', 'source_ip' => null],
        ])
        ->and(DB::select('SELECT cases_checked, cases_repaired, missing, extra FROM cases.exclusion_checks ORDER BY checked_at'))->toEqual([
            (object) ['cases_checked' => $cases, 'cases_repaired' => 0, 'missing' => 0, 'extra' => 0],
            (object) ['cases_checked' => $cases, 'cases_repaired' => 2, 'missing' => 1, 'extra' => 2],
        ]);

    $this->artisan('gms:exclusions-check')->expectsOutput("Checked {$cases} case(s); repaired 0 (0 missing, 0 extra).")->assertSuccessful();
});

it('runs the re-check only as the worker, and shows its record to no staff role', function () {
    expect(rptState('SELECT cases.check_exclusions()', [], 'gms_staff'))->toBe('42501')
        ->and(rptState('SELECT cases.check_exclusions()', [], 'gms_citizen'))->toBe('42501')
        ->and(rptState('SELECT cases.check_exclusions()', [], 'gms_worker'))->toBe('')
        ->and(rptState('SELECT * FROM cases.exclusion_checks', [], 'gms_staff'))->toBe('42501')
        ->and(rptState('SELECT * FROM cases.case_descent', [], 'gms_staff'))->toBe('42501')
        ->and(rptState('SELECT cases.sync_exclusions(?::uuid)', [$this->case], 'gms_staff'))->toBe('42501')
        ->and(rptState('SELECT cases.sync_exclusions(?::uuid)', [$this->case], 'gms_worker'))->toBe('42501')
        ->and(rptState('SELECT * FROM cases.expected_exclusions(?::uuid)', [$this->case], 'gms_staff'))->toBe('42501');
});

/** T21 as the supervisor, with its step-up: merge $case into $primary. */
function rptMerge(string $case, string $primary): void
{
    StaffContext::run(test()->supervisor->id, fn () => DB::select("SELECT access.record_step_up('case.merge_case', ?::uuid)", [$case]));
    app(TransitionCase::class)->handle(test()->supervisor, $case, CaseAction::MergeCase, 'supervisor', primaryCaseId: $primary, sourceIp: '192.0.2.98');
}

it('shares exclusions both ways between a merged case and its primary while the merge stands (Q202)', function () {
    $merged = $this->case('HR-2026-RPT13', $this->office);
    $unrelated = $this->case('HR-2026-RPT14', $this->office);
    rptAdd($this->triage, $this->clerkOfficial);
    rptAdd($this->triage, $this->clerk2Official, case: $merged);
    $both = ['Clerk Rpt:reported_official', 'Clerk Two Rpt:reported_official', 'Manager Rpt:line_manager'];

    expect(rptSees($this->clerk, $merged))->toBeTrue()
        ->and(rptSees($this->clerk2))->toBeTrue();

    rptMerge($merged, $this->case);

    expect(rptExcluded())->toBe($both)
        ->and(rptExcluded($merged))->toBe($both)
        ->and(rptExcluded($unrelated))->toBe([])
        ->and(rptSees($this->clerk, $merged))->toBeFalse()
        ->and(rptSees($this->clerk2))->toBeFalse()
        ->and(rptSees($this->clerk, $unrelated))->toBeTrue()
        ->and(app(CheckExclusions::class)->handle()['cases_repaired'])->toBe(0);

    // A later change on either case reaches the other: the clerks' post now reports to the head.
    DB::update('UPDATE directory.positions SET parent_position_id = ? WHERE id = ?', [$this->headPost, $this->clerkPost]);
    $now = ['Clerk Rpt:reported_official', 'Clerk Two Rpt:reported_official', 'Head Rpt:line_manager'];
    expect(rptExcluded())->toBe($now)->and(rptExcluded($merged))->toBe($now);

    // Reopened (T22 clears primary_case_id), the cases are separate again, each with its own.
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation', state_changed_at = now(), closure_reason = NULL, closed_at = NULL, primary_case_id = NULL WHERE id = ?", [$merged]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect(rptExcluded())->toBe(['Clerk Rpt:reported_official', 'Head Rpt:line_manager'])
        ->and(rptExcluded($merged))->toBe(['Clerk Two Rpt:reported_official', 'Head Rpt:line_manager'])
        ->and(rptSees($this->clerk, $merged))->toBeTrue()
        ->and(app(CheckExclusions::class)->handle()['cases_repaired'])->toBe(0);
});
