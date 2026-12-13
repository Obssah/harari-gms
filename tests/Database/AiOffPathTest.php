<?php

use App\Actions\Cases\ProposeResolution;
use App\Actions\Cases\TransitionCase;
use App\Domain\Cases\CaseAction;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
| AI off (architecture.md §11 test 8; ADR-0012 rule 1; issue #619). With
| every AI kill switch off and no AI sidecar to call (any outgoing HTTP
| request fails the test), a grievance goes the whole way: the citizen
| files it on /api/v1, staff triage, route, accept, propose and approve a
| resolution, the citizen rates it and the case closes (T1, T2, T3, T5,
| T11, T12, T15). No AI suggestion is written on the way. Synthetic staff,
| office and texts only.
*/

const AOF_PIN = '492107';

function aofStaff(string $name, string $role, ?string $office): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/**
 * Run $callback as a runtime role, and keep what it did.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function aofAs(string $role, Closure $callback): mixed
{
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE '.$role);
    $result = $callback();
    DB::statement('SET LOCAL ROLE NONE');
    DB::commit();

    return $result;
}

function aofStaffAct(StaffUser $user, string $case, CaseAction $action, string $role, ?string $office = null): string
{
    if ($action->needsStepUp()) {
        test()->stepUp($user->id, $action->stepUpAction(), $case);
    }

    return aofAs('gms_staff', fn (): string => app(TransitionCase::class)->handle($user, $case, $action, $role, officeId: $office));
}

function aofState(string $case): string
{
    return (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$case]);
}

beforeEach(function () {
    // Every AI capability off, for every language.
    DB::update('UPDATE ai.capability_switches SET enabled = false');
    // No AI sidecar: no request leaves the application.
    Http::preventStrayRequests();

    $this->granter = $this->staff('Granter Aof');
    $this->approver = $this->staff('Approver Aof');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-AOF', 'Synthetic office') RETURNING id");
    $this->triage = aofStaff('Triage Aof', 'triage_officer', null);
    $this->officer = aofStaff('Officer Aof', 'case_officer', $this->office);
    $this->supervisor = aofStaff('Supervisor Aof', 'supervisor', $this->office);
});

it('has every AI capability off, for every language', function () {
    expect(DB::scalar('SELECT count(*) FROM ai.capability_switches'))->toBeGreaterThan(0)
        ->and(DB::scalar('SELECT count(*) FROM ai.capability_switches WHERE enabled'))->toBe(0)
        ->and(DB::scalar('SELECT bool_or(ai.capability_enabled(capability, locale)) FROM ai.capability_switches'))->toBeFalse();
});

it('takes a grievance from filing through resolution to closure', function () {
    // T1: the citizen files.
    $filed = aofAs('gms_citizen', fn () => $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => AOF_PIN,
    ])->assertCreated());
    $case = (string) $filed->json('case_id');
    $bearer = ['Authorization' => 'Bearer '.$filed->json('proof')];
    expect(aofState($case))->toBe('registered');

    // T2, T3, T5: triage, route to the office, the officer accepts.
    expect(aofStaffAct($this->triage, $case, CaseAction::StartTriage, 'triage_officer'))->toBe('T2')
        ->and(aofStaffAct($this->triage, $case, CaseAction::RouteCase, 'triage_officer', $this->office))->toBe('T3')
        ->and(aofStaffAct($this->officer, $case, CaseAction::AcceptCase, 'case_officer'))->toBe('T5')
        ->and(aofState($case))->toBe('investigation');

    // T11, T12: the officer proposes, the supervisor approves.
    aofAs('gms_staff', fn (): string => app(ProposeResolution::class)->handle(
        $this->officer, $case, 'case_officer', 'remedied',
        'Synthetic: the office issued the permit.', 'Synthetic: permits are now issued within ten working days.', 'late_service',
    ));
    expect(aofState($case))->toBe('pending_approval')
        ->and(aofStaffAct($this->supervisor, $case, CaseAction::ApproveResolution, 'supervisor'))->toBe('T12')
        ->and(aofState($case))->toBe('resolved');

    // The citizen sees the decision, rates it well, and the case closes (T15).
    aofAs('gms_citizen', function () use ($case, $bearer): void {
        $this->getJson("/api/v1/cases/{$case}", $bearer)->assertOk();
        $this->postJson("/api/v1/cases/{$case}/rating", ['score' => 5], $bearer)
            ->assertOk()->assertExactJson(['appeal_unlocked' => false]);
    });
    expect(aofState($case))->toBe('closed')
        ->and(DB::scalar('SELECT closure_reason FROM cases.cases WHERE id = ?', [$case]))->toBe('resolved')
        ->and(array_map(fn (object $row): string => $row->step, DB::select(
            "SELECT concat(data->>'from', '>', data->>'to') AS step FROM audit.events WHERE case_id = ? AND action = 'case.state_changed' ORDER BY id",
            [$case],
        )))->toBe([
            '>registered', 'registered>triage', 'triage>assigned', 'assigned>investigation',
            'investigation>pending_approval', 'pending_approval>resolved', 'resolved>closed',
        ])
        ->and(DB::scalar('SELECT count(*) FROM ai.suggestions WHERE case_id = ?', [$case]))->toBe(0);
});
