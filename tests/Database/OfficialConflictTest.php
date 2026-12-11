<?php

use App\Actions\Cases\AddReportedParty;
use App\Actions\Cases\ClearConflict;
use App\Actions\Cases\DeclareConflict;
use App\Actions\Cases\DeclareConflictAboutOfficial;
use App\Actions\Cases\ListConflictDeclarations;
use App\Actions\Cases\RemoveReportedParty;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Conflict declarations about an official (issue #228; domain-model.md
| §5 rules 1, 3 and 5; Q82). Synthetic directory, staff and cases only.
| Office A has a manager and a clerk under the manager; office B has one
| post. The declarer is a case officer in office A with no link to
| either official.
*/

/** A member of staff with $role, scoped to one office, or to the region (null). */
function ocdStaff(string $name, string $role, ?string $office): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function ocdOffice(string $code): string
{
    return (string) DB::scalar('INSERT INTO directory.offices (code, name) VALUES (?, ?) RETURNING id', [$code, 'Synthetic office '.$code]);
}

function ocdPosition(string $office, string $code, ?string $parent = null): string
{
    $unit = DB::scalar('SELECT id FROM directory.units WHERE office_id = ?', [$office])
        ?? DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-1', 'Synthetic unit') RETURNING id", [$office]);

    return (string) DB::scalar(
        "INSERT INTO directory.positions (unit_id, code, title, rank, parent_position_id) VALUES (?, ?, 'Synthetic post', 3, ?) RETURNING id",
        [$unit, $code, $parent],
    );
}

function ocdOfficial(string $position, string $name, ?StaffUser $staff = null): string
{
    return (string) DB::scalar(
        'INSERT INTO directory.officials (position_id, display_name, staff_user_id) VALUES (?, ?, ?) RETURNING id',
        [$position, $name, $staff?->id],
    );
}

function ocdDeclare(StaffUser $user, ?string $official = null, string $reason = 'The clerk is my brother-in-law.'): string
{
    return app(DeclareConflictAboutOfficial::class)->handle($user, $official ?? test()->clerkOfficial, $reason, '192.0.2.97');
}

function ocdAdd(string $case, ?string $official = null): string
{
    return app(AddReportedParty::class)->handle(test()->triage, $case, test()->office, $official ?? test()->clerkOfficial, '192.0.2.95');
}

function ocdRemove(string $case, string $party): void
{
    StaffContext::run(test()->supervisor->id, fn () => DB::select("SELECT access.record_step_up('case.party_remove', ?::uuid)", [$case]));
    app(RemoveReportedParty::class)->handle(test()->supervisor, $party, 'Named in error: another office.', '192.0.2.96');
}

function ocdStepUp(StaffUser $user, ?string $case = null): void
{
    StaffContext::run($user->id, fn () => DB::select("SELECT access.record_step_up('conflict.clear', ?::uuid)", [$case]));
}

function ocdClear(StaffUser $user, string $declaration, string $reason = 'Checked: not related.'): void
{
    app(ClearConflict::class)->handle($user, $declaration, $reason, '192.0.2.98');
}

/**
 * A case's exclusions, as "name:source", sorted.
 *
 * @return list<string>
 */
function ocdExcluded(string $case): array
{
    return array_map(fn (object $r): string => $r->name.':'.$r->source, DB::select(
        'SELECT s.name, e.source FROM cases.case_exclusions e JOIN access.staff_users s ON s.id = e.staff_id
         WHERE e.case_id = ? ORDER BY s.name, e.source',
        [$case],
    ));
}

function ocdSees(StaffUser $user, string $case): bool
{
    return test()->asRole('gms_staff', $user->id, fn () => (bool) DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?', [$case]));
}

/** @return list<array<string, mixed>> */
function ocdList(StaffUser $user, ?string $official = null, bool $openOnly = false): array
{
    return test()->asRole('gms_staff', $user->id, fn () => app(ListConflictDeclarations::class)->handle($user, null, $openOnly, $official));
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function ocdState(string $sql, array $bindings = []): string
{
    DB::beginTransaction();
    try {
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

/** @return list<object> */
function ocdAudit(): array
{
    return DB::select(
        "SELECT action, actor_ref, actor_role, case_id, subject, data, host(source_ip) AS ip FROM audit.events
         WHERE action LIKE 'conflict.%' ORDER BY id",
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ocd');
    $this->approver = $this->staff('Approver Ocd');
    $this->office = ocdOffice('OFF-OCD-A');
    $this->otherOffice = ocdOffice('OFF-OCD-B');

    $this->declarer = ocdStaff('Declarer Ocd', 'case_officer', $this->office);
    $this->clerk = ocdStaff('Clerk Ocd', 'case_officer', $this->office);
    $this->managerPost = ocdPosition($this->office, 'P-MGR');
    $this->clerkPost = ocdPosition($this->office, 'P-CLK', $this->managerPost);
    $this->managerOfficial = ocdOfficial($this->managerPost, 'Synthetic Manager');
    $this->clerkOfficial = ocdOfficial($this->clerkPost, 'Synthetic Clerk', $this->clerk);
    $this->elsewhereOfficial = ocdOfficial(ocdPosition($this->otherOffice, 'P-B'), 'Synthetic Elsewhere');

    $this->triage = ocdStaff('Triage Ocd', 'triage_officer', null);
    $this->supervisor = ocdStaff('Supervisor Ocd', 'supervisor', null);
    $this->officeSupervisor = ocdStaff('Office Supervisor Ocd', 'supervisor', $this->office);
    $this->otherSupervisor = ocdStaff('Other Supervisor Ocd', 'supervisor', $this->otherOffice);

    $this->case = $this->case('HR-2026-OCD01', $this->office);
    $this->case2 = $this->case('HR-2026-OCD02', $this->office);
    $this->case3 = $this->case('HR-2026-OCD03', $this->office);
});

it('excludes the declarer at once from every case naming the official, and from no other', function () {
    ocdAdd($this->case);
    ocdAdd($this->case2);
    ocdAdd($this->case3, $this->managerOfficial);

    $id = ocdDeclare($this->declarer, reason: "  The clerk is my brother-in-law.\n");

    expect(ocdSees($this->declarer, $this->case))->toBeFalse()
        ->and(ocdSees($this->declarer, $this->case2))->toBeFalse()
        ->and(ocdSees($this->declarer, $this->case3))->toBeTrue()
        ->and(ocdExcluded($this->case))->toBe(['Clerk Ocd:reported_official', 'Declarer Ocd:declaration'])
        ->and(ocdExcluded($this->case3))->toBe([])
        ->and(DB::selectOne('SELECT case_id, official_id, staff_id, reason, cleared_at FROM cases.conflict_declarations WHERE id = ?', [$id]))
        ->toEqual((object) ['case_id' => null, 'official_id' => $this->clerkOfficial, 'staff_id' => $this->declarer->id,
            'reason' => 'The clerk is my brother-in-law.', 'cleared_at' => null])
        ->and(ocdAudit())->toEqual([(object) ['action' => 'conflict.declared', 'actor_ref' => $this->declarer->id, 'actor_role' => null,
            'case_id' => null, 'subject' => 'cases.conflict_declarations:'.$id, 'data' => '{}', 'ip' => '192.0.2.97']]);
});

it('reaches a case that names the official later, and stops when the party is removed', function () {
    ocdDeclare($this->declarer);
    expect(ocdSees($this->declarer, $this->case))->toBeTrue()
        ->and(DB::scalar('SELECT count(*) FROM cases.case_exclusions'))->toBe(0);

    $party = ocdAdd($this->case);
    ocdAdd($this->case2, $this->managerOfficial);
    expect(ocdExcluded($this->case))->toBe(['Clerk Ocd:reported_official', 'Declarer Ocd:declaration'])
        ->and(ocdExcluded($this->case2))->toBe([]);

    ocdRemove($this->case, $party);
    expect(ocdExcluded($this->case))->toBe([])
        ->and(ocdSees($this->declarer, $this->case))->toBeTrue();
});

it('never reaches a case whose reported official is unknown', function () {
    ocdDeclare($this->declarer);
    ocdAdd($this->case, null);
    app(AddReportedParty::class)->handle($this->triage, $this->case2, $this->office, null, '192.0.2.95');

    expect(ocdExcluded($this->case))->toBe(['Clerk Ocd:reported_official', 'Declarer Ocd:declaration'])
        ->and(ocdExcluded($this->case2))->toBe([]);
});

it('keeps each case to its own declarations when another case is refreshed', function () {
    ocdAdd($this->case);
    ocdDeclare($this->declarer);
    app(DeclareConflict::class)->handle($this->clerk, $this->case2, 'The complainant is my cousin.');

    ocdAdd($this->case3, $this->managerOfficial);

    expect(ocdExcluded($this->case))->toBe(['Clerk Ocd:reported_official', 'Declarer Ocd:declaration'])
        ->and(ocdExcluded($this->case2))->toBe(['Clerk Ocd:declaration'])
        ->and(ocdExcluded($this->case3))->toBe([]);
});

it('keeps the declaration exclusions when the directory changes', function () {
    ocdAdd($this->case);
    ocdDeclare($this->declarer);
    $newPost = ocdPosition($this->office, 'P-NEW');
    DB::update('UPDATE directory.officials SET position_id = ? WHERE id = ?', [$newPost, $this->clerkOfficial]);

    expect(ocdExcluded($this->case))->toBe(['Clerk Ocd:reported_official', 'Declarer Ocd:declaration']);
});

it('lets a supervisor covering the official clear it with a reason and a step-up naming no case', function () {
    ocdAdd($this->case);
    $id = ocdDeclare($this->declarer);

    ocdStepUp($this->officeSupervisor, $this->case);
    expect(fn () => ocdClear($this->officeSupervisor, $id))->toThrow(StepUpRequired::class);

    ocdStepUp($this->officeSupervisor);
    ocdClear($this->officeSupervisor, $id, "  Checked: not related.\n");

    expect(ocdSees($this->declarer, $this->case))->toBeTrue()
        ->and(ocdExcluded($this->case))->toBe(['Clerk Ocd:reported_official'])
        ->and(DB::selectOne('SELECT cleared_by, clear_reason FROM cases.conflict_declarations WHERE id = ?', [$id]))
        ->toEqual((object) ['cleared_by' => $this->officeSupervisor->id, 'clear_reason' => 'Checked: not related.'])
        ->and(ocdAudit()[1])->toEqual((object) ['action' => 'conflict.cleared', 'actor_ref' => $this->officeSupervisor->id,
            'actor_role' => 'supervisor', 'case_id' => null, 'subject' => 'cases.conflict_declarations:'.$id, 'data' => '{}', 'ip' => '192.0.2.98']);

    $again = ocdDeclare($this->declarer);
    expect(ocdExcluded($this->case))->toBe(['Clerk Ocd:reported_official', 'Declarer Ocd:declaration']);

    ocdStepUp($this->supervisor);
    ocdClear($this->supervisor, $again);
    expect(ocdExcluded($this->case))->toBe(['Clerk Ocd:reported_official']);
});

it('lets only a supervisor whose scope covers the official clear it, once, with a reason', function () {
    $id = ocdDeclare($this->declarer);
    $officer = ocdStaff('Officer Ocd', 'case_officer', null);
    foreach ([$this->otherSupervisor, $officer, $this->supervisor] as $user) {
        ocdStepUp($user);
    }

    expect(fn () => ocdClear($this->otherSupervisor, $id))->toThrow(CaseNotFound::class)
        ->and(fn () => ocdClear($officer, $id))->toThrow(TransitionRefused::class)
        ->and(fn () => ocdClear($this->supervisor, $id, " \n"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ocdClear($this->supervisor, $id, str_repeat('x', 1001)))->toThrow(InvalidArgumentException::class)
        ->and(DB::scalar('SELECT cleared_at FROM cases.conflict_declarations WHERE id = ?', [$id]))->toBeNull();

    ocdClear($this->supervisor, $id);
    ocdStepUp($this->supervisor);
    expect(fn () => ocdClear($this->supervisor, $id))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => ocdClear($this->supervisor, '00000000-0000-7000-8000-00000000dead'))->toThrow(CaseNotFound::class);

    $elsewhere = ocdDeclare($this->declarer, $this->elsewhereOfficial);
    ocdStepUp($this->officeSupervisor);
    ocdStepUp($this->otherSupervisor);
    expect(fn () => ocdClear($this->officeSupervisor, $elsewhere))->toThrow(CaseNotFound::class);
    ocdClear($this->otherSupervisor, $elsewhere);
    expect(DB::scalar('SELECT cleared_by FROM cases.conflict_declarations WHERE id = ?', [$elsewhere]))->toBe($this->otherSupervisor->id);
});

it('never lets the declarer clear their own declaration about an official', function () {
    $id = ocdDeclare($this->officeSupervisor);
    ocdStepUp($this->officeSupervisor);

    expect(fn () => ocdClear($this->officeSupervisor, $id))->toThrow(TransitionRefused::class)
        ->and(DB::scalar('SELECT cleared_at FROM cases.conflict_declarations WHERE id = ?', [$id]))->toBeNull();
});

it('keeps the exclusion while any open declaration still covers the case', function () {
    ocdAdd($this->case);
    ocdAdd($this->case, $this->managerOfficial);
    $onCase = app(DeclareConflict::class)->handle($this->declarer, $this->case, 'The complainant is my cousin.');
    $aboutClerk = ocdDeclare($this->declarer);
    $aboutManager = ocdDeclare($this->declarer, $this->managerOfficial);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case2, $this->declarer->id]);

    ocdStepUp($this->supervisor, $this->case);
    ocdClear($this->supervisor, $onCase);
    expect(ocdExcluded($this->case))->toBe(['Clerk Ocd:reported_official', 'Declarer Ocd:declaration']);

    ocdStepUp($this->supervisor);
    ocdClear($this->supervisor, $aboutClerk);
    expect(ocdExcluded($this->case))->toContain('Declarer Ocd:declaration');

    ocdStepUp($this->supervisor);
    ocdClear($this->supervisor, $aboutManager);
    expect(ocdExcluded($this->case))->toBe(['Clerk Ocd:reported_official'])
        ->and(ocdExcluded($this->case2))->toBe(['Declarer Ocd:manual'])
        ->and(ocdSees($this->declarer, $this->case))->toBeTrue();
});

it('refuses a declaration about an unknown official, without a reason, twice, or without a member of staff', function () {
    expect(fn () => ocdDeclare($this->declarer, '00000000-0000-7000-8000-00000000dead'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ocdDeclare($this->declarer, reason: " \t\n"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ocdDeclare($this->declarer, reason: str_repeat('x', 1001)))->toThrow(InvalidArgumentException::class);

    ocdDeclare($this->declarer, reason: str_repeat('x', 1000));
    expect(fn () => ocdDeclare($this->declarer))->toThrow(TransitionNotAllowed::class)
        ->and(ocdDeclare($this->clerk))->toBeString()
        ->and(fn () => $this->asRole('gms_staff', null, fn () => DB::scalar(
            'SELECT cases.declare_conflict_about_official(?::uuid, ?, NULL)', [$this->clerkOfficial, 'A reason.'])))
        ->toThrow(QueryException::class, 'only staff declare')
        ->and(DB::scalar('SELECT count(*) FROM cases.conflict_declarations'))->toBe(2);
});

it('names a case or an official, never both, keeps one open per person and official, and never changes the official', function () {
    $insert = fn (?string $case, ?string $official): string => ocdState(
        "INSERT INTO cases.conflict_declarations (case_id, official_id, staff_id, reason) VALUES (?, ?, ?, 'r')",
        [$case, $official, $this->declarer->id],
    );
    expect($insert($this->case, $this->clerkOfficial))->toBe('23514')
        ->and($insert(null, null))->toBe('23514')
        ->and($insert(null, $this->clerkOfficial))->toBe('');

    $id = ocdDeclare($this->declarer);
    expect($insert(null, $this->clerkOfficial))->toBe('23505')
        ->and($insert(null, $this->managerOfficial))->toBe('')
        ->and(ocdState('UPDATE cases.conflict_declarations SET official_id = ? WHERE id = ?', [$this->managerOfficial, $id]))->toBe('55000')
        ->and(ocdState('UPDATE cases.conflict_declarations SET official_id = NULL, case_id = ? WHERE id = ?', [$this->case, $id]))->toBe('55000')
        ->and(ocdState('DELETE FROM cases.conflict_declarations WHERE id = ?', [$id]))->toBe('55000');
});

it('lists declarations about an official to the declarer and to supervisors covering the official', function () {
    $first = ocdDeclare($this->declarer, reason: 'First reason.');
    ocdStepUp($this->supervisor);
    ocdClear($this->supervisor, $first);
    $second = ocdDeclare($this->declarer, reason: 'Second reason.');
    $elsewhere = ocdDeclare($this->clerk, $this->elsewhereOfficial, 'Elsewhere reason.');
    $onCase = app(DeclareConflict::class)->handle($this->clerk, $this->case, 'The complainant is my cousin.');

    $mine = ocdList($this->declarer);
    expect(array_column($mine, 'id'))->toBe([$second, $first])
        ->and($mine[0])->toMatchArray([
            'case_id' => null, 'official_id' => $this->clerkOfficial, 'official_name' => 'Synthetic Clerk',
            'staff_id' => $this->declarer->id, 'staff_name' => 'Declarer Ocd', 'reason' => 'Second reason.', 'cleared_at' => null,
        ])
        ->and(array_column(ocdList($this->declarer, openOnly: true), 'id'))->toBe([$second])
        ->and(array_column(ocdList($this->supervisor), 'id'))->toBe([$onCase, $elsewhere, $second, $first])
        ->and(array_column(ocdList($this->supervisor, $this->clerkOfficial), 'id'))->toBe([$second, $first])
        ->and(array_column(ocdList($this->officeSupervisor), 'id'))->toBe([$onCase, $second, $first])
        ->and(array_column(ocdList($this->otherSupervisor), 'id'))->toBe([$elsewhere])
        ->and(ocdList($this->triage))->toBe([])
        ->and(ocdList($this->clerk, $this->clerkOfficial))->toBe([]);

    $caseRow = array_values(array_filter(ocdList($this->clerk), fn (array $r): bool => $r['id'] === $onCase))[0];
    expect($caseRow)->toMatchArray(['case_id' => $this->case, 'official_id' => null, 'official_name' => null]);
});

it('lets only staff declare about an official or test the scope', function () {
    $callers = fn (string $function): array => array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r
         WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')
           AND has_function_privilege(r.rolname, ?, 'EXECUTE')
         ORDER BY r.rolname",
        [$function],
    ), 'rolname');

    expect($callers('cases.declare_conflict_about_official(uuid, text, inet)'))->toBe(['gms_staff'])
        ->and($callers('cases.staff_covers_official(uuid)'))->toBe(['gms_staff'])
        ->and($callers('cases.refresh_exclusions(uuid)'))->toBe([]);
});

it('tells whether the signed-in scope covers an official\'s office', function () {
    $covers = fn (StaffUser $user, string $official): bool => (bool) $this->asRole('gms_staff', $user->id,
        fn () => DB::scalar('SELECT cases.staff_covers_official(?::uuid)', [$official]));

    expect($covers($this->officeSupervisor, $this->clerkOfficial))->toBeTrue()
        ->and($covers($this->officeSupervisor, $this->elsewhereOfficial))->toBeFalse()
        ->and($covers($this->otherSupervisor, $this->elsewhereOfficial))->toBeTrue()
        ->and($covers($this->supervisor, $this->elsewhereOfficial))->toBeTrue()
        ->and($covers(StaffUser::query()->findOrFail($this->staff('No Scope Ocd')), $this->clerkOfficial))->toBeFalse();
});

it('never shows a regional supervisor the declarations on a case hidden from them', function () {
    $onCase = app(DeclareConflict::class)->handle($this->clerk, $this->case, 'The complainant is my cousin.');
    $about = ocdDeclare($this->declarer);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->supervisor->id]);

    expect(ocdSees($this->supervisor, $this->case))->toBeFalse()
        ->and(array_column(ocdList($this->supervisor), 'id'))->toBe([$about])
        ->and(array_column(ocdList($this->officeSupervisor), 'id'))->toBe([$about, $onCase]);
});
