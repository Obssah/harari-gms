<?php

use App\Actions\Cases\ListMergedCases;
use App\Actions\Cases\TransitionCase;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/*
| Merging cases, T21 (issue #321; staff-console-map.md C08; domain-model.md
| §3.3; Q121): step-up, a primary the supervisor can see, no merge of a
| case others are merged into, and the merges around a case on C05.
| Synthetic staff and cases only.
*/

const CMG_OFFICE = '00000000-0000-7000-8000-000000000f81';

const CMG_OTHER_OFFICE = '00000000-0000-7000-8000-000000000f82';

/** A member of staff with $role, scoped to the region, or to one office. */
function cmgStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** A fresh step-up grant for merging $case, as $user. Returns its id. */
function cmgStepUp(StaffUser $user, string $case): string
{
    return (string) StaffContext::run($user->id, fn () => DB::scalar('SELECT access.record_step_up(?, ?::uuid)', ['case.merge_case', $case]));
}

/** T21: merge $case into $primary as $user, with a step-up unless told not to. */
function cmgMerge(StaffUser $user, string $case, ?string $primary, bool $stepUp = true): string
{
    if ($stepUp) {
        cmgStepUp($user, $case);
    }

    return app(TransitionCase::class)->handle($user, $case, CaseAction::MergeCase, 'supervisor', primaryCaseId: $primary, sourceIp: '192.0.2.91');
}

/** @return array<string, mixed> the merges around $case as $user sees them, under the staff role */
function cmgList(StaffUser $user, string $case): array
{
    return test()->asRole('gms_staff', $user->id, fn () => app(ListMergedCases::class)->handle($user, $case));
}

/** The step-up grants of $user that are not yet spent. */
function cmgUnspent(StaffUser $user): int
{
    return (int) DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE staff_user_id = ? AND used_at IS NULL', [$user->id]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cmg');
    $this->approver = $this->staff('Approver Cmg');
    $this->a = $this->case('HR-2026-CMG01', CMG_OFFICE);
    $this->p = $this->case('HR-2026-CMG02', CMG_OFFICE);
    $this->supervisor = cmgStaff('Supervisor Cmg', 'supervisor');
});

it('asks for a step-up, then merges and spends the grant', function () {
    try {
        cmgMerge($this->supervisor, $this->a, $this->p, stepUp: false);
        $this->fail('expected a step-up request');
    } catch (StepUpRequired $e) {
        expect($e->action)->toBe('case.merge_case')
            ->and($e->caseId)->toBe($this->a);
    }

    $grant = cmgStepUp($this->supervisor, $this->a);
    expect(app(TransitionCase::class)->handle($this->supervisor, $this->a, CaseAction::MergeCase, 'supervisor', primaryCaseId: $this->p))->toBe('T21')
        ->and(DB::selectOne('SELECT state, closure_reason, primary_case_id FROM cases.cases WHERE id = ?', [$this->a]))
        ->toEqual((object) ['state' => 'closed', 'closure_reason' => 'merged', 'primary_case_id' => $this->p])
        ->and(DB::scalar('SELECT used_at IS NOT NULL FROM access.step_up_grants WHERE id = ?', [$grant]))->toBeTrue()
        ->and(DB::scalar("SELECT data->>'step_up_grant_id' FROM audit.events WHERE case_id = ? AND action = 'case.state_changed'", [$this->a]))->toBe($grant)
        ->and(DB::scalar('SELECT needs_step_up FROM cases.transition_rules WHERE code = ? LIMIT 1', ['T21']))->toBeTrue()
        ->and(CaseAction::MergeCase->needsStepUp())->toBeTrue();
});

it('refuses a primary the person cannot see as it refuses a missing one, and keeps the grant', function () {
    $local = cmgStaff('Local Supervisor Cmg', 'supervisor', CMG_OFFICE);
    $elsewhere = $this->case('HR-2026-CMG03', CMG_OTHER_OFFICE);
    $excluded = $this->case('HR-2026-CMG04', CMG_OFFICE);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$excluded, $local->id]);
    cmgStepUp($local, $this->a);

    expect(fn () => cmgMerge($local, $this->a, $elsewhere, stepUp: false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cmgMerge($local, $this->a, $excluded, stepUp: false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cmgMerge($local, $this->a, '00000000-0000-7000-8000-000000000f99', stepUp: false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cmgMerge($local, $this->a, null, stepUp: false))->toThrow(InvalidArgumentException::class)
        ->and(cmgUnspent($local))->toBe(1)
        ->and(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->a]))->toBe('registered');

    // The same primaries are fine for a supervisor who sees them.
    expect(cmgMerge($this->supervisor, $this->a, $elsewhere))->toBe('T21');
});

it('reports a case hidden from the person as not found, whatever the primary', function () {
    $local = cmgStaff('Local Supervisor Cmg', 'supervisor', CMG_OFFICE);
    $hidden = $this->case('HR-2026-CMG05', CMG_OTHER_OFFICE);
    $alsoHidden = $this->case('HR-2026-CMG06', CMG_OTHER_OFFICE);

    expect(fn () => cmgMerge($local, $hidden, $alsoHidden, stepUp: false))->toThrow(CaseNotFound::class)
        ->and(fn () => cmgMerge($local, $hidden, $this->p, stepUp: false))->toThrow(CaseNotFound::class);
});

it('never merges a case that others are merged into, but merges the other way', function () {
    $c = $this->case('HR-2026-CMG07', CMG_OFFICE);
    cmgMerge($this->supervisor, $this->a, $this->p);

    try {
        cmgMerge($this->supervisor, $this->p, $c);
        $this->fail('expected a refusal');
    } catch (TransitionNotAllowed $e) {
        expect($e->getPrevious()?->getMessage())->toContain('other cases are merged into this one');
    }

    expect(cmgUnspent($this->supervisor))->toBe(1)
        ->and(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->p]))->toBe('registered')
        ->and(cmgMerge($this->supervisor, $c, $this->p))->toBe('T21')
        ->and((int) DB::scalar('SELECT count(*) FROM cases.cases WHERE primary_case_id = ?', [$this->p]))->toBe(2);
});

it('lists the merges around a case, as the person sees them', function () {
    $officer = cmgStaff('Officer Cmg', 'case_officer', CMG_OFFICE);
    $c = $this->case('HR-2026-CMG08', CMG_OFFICE);
    $hidden = $this->case('HR-2026-CMG09', CMG_OTHER_OFFICE);
    $x = $this->case('HR-2026-CMG10', CMG_OFFICE);
    $hiddenPrimary = $this->case('HR-2026-CMG11', CMG_OTHER_OFFICE);
    cmgMerge($this->supervisor, $this->a, $this->p);
    cmgMerge($this->supervisor, $c, $this->p);
    cmgMerge($this->supervisor, $hidden, $this->p);
    cmgMerge($this->supervisor, $x, $hiddenPrimary);
    // The later merge first in id order, the earlier in time.
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET closed_at = closed_at - interval '1 hour' WHERE id = ?", [$c]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    $p = cmgList($officer, $this->p);
    expect($p['merged_into'])->toBeNull()
        ->and(array_column($p['merged_here'], 'case_id'))->toBe([$c, $this->a])
        ->and($p['merged_here'][1])->toMatchArray(['case_id' => $this->a, 'reference' => 'HR-2026-CMG01'])
        ->and(array_keys($p['merged_here'][0]))->toBe(['case_id', 'reference', 'closed_at'])
        ->and(array_column(cmgList($this->supervisor, $this->p)['merged_here'], 'case_id'))->toBe([$c, $this->a, $hidden])
        ->and(cmgList($officer, $this->a))->toBe([
            'merged_into' => ['case_id' => $this->p, 'reference' => 'HR-2026-CMG02', 'state' => 'registered'],
            'merged_here' => [],
        ])
        ->and(cmgList($officer, $x)['merged_into'])->toBeNull()
        ->and(cmgList($this->supervisor, $x)['merged_into'])->toMatchArray(['case_id' => $hiddenPrimary])
        ->and(fn () => cmgList($officer, $hidden))->toThrow(CaseNotFound::class)
        ->and(fn () => cmgList($officer, '00000000-0000-7000-8000-000000000f99'))->toThrow(CaseNotFound::class);
});
