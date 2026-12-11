<?php

use App\Actions\Access\DecideRoleRequest;
use App\Actions\Access\EndRole;
use App\Actions\Access\ListRoleRequests;
use App\Actions\Access\RequestRole;
use App\Domain\Access\RoleChangeNotAllowed;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Granting and ending staff roles (D11; issue #250; data-model.md §3.7,
| §5.2; ADR-0023; Q92). Synthetic staff and reasons only.
*/

const RLG_REASON = 'Synthetic: joins the office as a case officer.';

function rlgStaff(string $name, ?string $role = null): StaffUser
{
    $id = test()->staff($name);
    if ($role !== null) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$id, $role, test()->granter, test()->approver],
        );
    }

    return StaffUser::query()->findOrFail($id);
}

/** Acting as $user from here on in this transaction, with a fresh step-up for $stepUp unless it is null. */
function rlgActAs(StaffUser $user, ?string $stepUp): void
{
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$user->id]);
    if ($stepUp !== null) {
        DB::select('SELECT access.record_step_up(?, NULL)', [$stepUp]);
    }
}

/** As gms_staff, rolled back at the end. */
function rlgRun(Closure $callback): mixed
{
    return test()->asRole('gms_staff', null, $callback);
}

/** What $callback throws, or null. */
function rlgThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

function rlgRequest(StaffUser $by, string $staffId, string $role = 'case_officer', string $kind = 'office', ?string $scopeId = 'office', ?string $locale = null, string $reason = RLG_REASON): string
{
    rlgActAs($by, RequestRole::STEP_UP_ACTION);

    return app(RequestRole::class)->handle($by, $staffId, $role, $kind, $scopeId === 'office' ? test()->office : $scopeId, $locale, $reason);
}

function rlgApprove(StaffUser $by, string $requestId): ?string
{
    rlgActAs($by, DecideRoleRequest::STEP_UP_ACTION);

    return app(DecideRoleRequest::class)->handle($by, $requestId, true);
}

/** @return list<?string> */
function rlgScopes(string $staffId): array
{
    return array_column(DB::select('SELECT office_id FROM access.staff_scopes WHERE staff_user_id = ? ORDER BY office_id NULLS FIRST', [$staffId]), 'office_id');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rlg');
    $this->approver = $this->staff('Approver Rlg');
    $this->adminA = rlgStaff('Admin A Rlg', 'administrator');
    $this->adminB = rlgStaff('Admin B Rlg', 'administrator');
    $this->joiner = rlgStaff('Joiner Rlg');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RLG-A', 'Synthetic office A') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RLG-B', 'Synthetic office B') RETURNING id");
    $this->unit = (string) DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'UNIT-RLG', 'Synthetic unit') RETURNING id", [$this->otherOffice]);
});

it('grants a role only after a second administrator approves it, and gives its case scope', function () {
    [$pending, $before, $made, $assignment, $request, $events, $scopes] = rlgRun(function () {
        $id = rlgRequest($this->adminA, $this->joiner->id, reason: '  '.RLG_REASON.'  ');
        $pending = DB::selectOne('SELECT role, scope_kind, scope_id, reason, requested_by, decision, request_step_up_id IS NOT NULL AS stepped FROM access.role_requests WHERE id = ?', [$id]);
        $before = rlgScopes($this->joiner->id);
        $made = rlgApprove($this->adminB, $id);

        return [
            $pending,
            $before,
            $made,
            DB::selectOne('SELECT staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_to FROM access.role_assignments WHERE id = ?', [$made]),
            DB::selectOne('SELECT decision, decided_by, decision_reason, assignment_id, decide_step_up_id IS NOT NULL AS stepped FROM access.role_requests WHERE id = ?', [$id]),
            rlgAsOwner(fn () => DB::select("SELECT action, actor_ref, subject, data FROM audit.events WHERE action LIKE 'access.role_%' ORDER BY id")),
            rlgScopes($this->joiner->id),
        ];
    });

    expect($pending)->toEqual((object) ['role' => 'case_officer', 'scope_kind' => 'office', 'scope_id' => $this->office, 'reason' => RLG_REASON,
        'requested_by' => $this->adminA->id, 'decision' => null, 'stepped' => true])
        ->and($before)->toBe([])
        ->and($assignment)->toEqual((object) ['staff_user_id' => $this->joiner->id, 'role' => 'case_officer', 'scope_kind' => 'office',
            'scope_id' => $this->office, 'granted_by' => $this->adminA->id, 'approved_by' => $this->adminB->id, 'valid_to' => null])
        ->and($request)->toEqual((object) ['decision' => 'approved', 'decided_by' => $this->adminB->id, 'decision_reason' => null, 'assignment_id' => $made, 'stepped' => true])
        ->and(array_column($events, 'action'))->toBe(['access.role_requested', 'access.role_granted'])
        ->and(array_column($events, 'actor_ref'))->toBe([$this->adminA->id, $this->adminB->id])
        ->and(json_decode($events[1]->data, true))->toMatchArray(['staff_user_id' => $this->joiner->id, 'role' => 'case_officer',
            'requested_by' => $this->adminA->id, 'assignment_id' => $made])
        ->and($scopes)->toBe([$this->office]);
});

it('derives the case scopes from every role in force', function () {
    $scopes = rlgRun(function () {
        $grant = function (string $role, string $kind, ?string $scopeId, ?string $locale = null): void {
            rlgApprove($this->adminB, rlgRequest($this->adminA, $this->joiner->id, $role, $kind, $scopeId, $locale));
        };
        $seen = [];
        $grant('translator', 'locale', null, 'am');
        $seen[] = rlgScopes($this->joiner->id);
        $grant('case_officer', 'unit', $this->unit);
        $seen[] = rlgScopes($this->joiner->id);
        $grant('supervisor', 'office', $this->otherOffice);
        $grant('office_head', 'office', $this->office);
        $seen[] = rlgScopes($this->joiner->id);
        $grant('auditor', 'region', null);
        $seen[] = rlgScopes($this->joiner->id);

        return $seen;
    });
    $both = [$this->office, $this->otherOffice];
    sort($both);

    expect($scopes[0])->toBe([])
        ->and($scopes[1])->toBe([$this->otherOffice])
        ->and($scopes[2])->toBe($both)
        ->and($scopes[3])->toBe([null, ...$both]);
});

it('lists every role with the scopes it takes and whether it gives a case scope', function () {
    $catalogue = collect(DB::select('SELECT role, scope_kinds, gives_case_scope FROM access.role_catalogue ORDER BY role'))
        ->mapWithKeys(fn (object $row) => [$row->role => [$row->scope_kinds, $row->gives_case_scope]])->all();

    expect(array_keys(array_filter($catalogue, fn (array $row) => $row[1])))->toBe(['appellate_officer', 'auditor', 'case_officer', 'dpo',
        'grievance_office_head', 'intake_clerk', 'office_head', 'president_office_viewer', 'supervisor', 'triage_officer'])
        ->and(array_keys(array_filter($catalogue, fn (array $row) => ! $row[1])))->toBe(['administrator', 'content_owner', 'independent_queue_handler',
            'language_reviewer', 'shutdown_deputy', 'translator'])
        ->and($catalogue['case_officer'][0])->toBe('{office,unit}')
        ->and($catalogue['intake_clerk'][0])->toBe('{office}')
        ->and($catalogue['translator'][0])->toBe('{locale}');
});

it('gives no case scope to a role without one', function () {
    $scopes = rlgRun(function () {
        foreach ([['administrator', 'region', null, null], ['content_owner', 'region', null, null], ['shutdown_deputy', 'region', null, null],
            ['independent_queue_handler', 'independent_queue', null, null], ['language_reviewer', 'locale', null, 'om']] as [$role, $kind, $id, $locale]) {
            rlgApprove($this->adminB, rlgRequest($this->adminA, $this->joiner->id, $role, $kind, $id, $locale));
        }

        return [rlgScopes($this->joiner->id), DB::scalar('SELECT count(*) FROM access.role_assignments WHERE staff_user_id = ?', [$this->joiner->id])];
    });

    expect($scopes)->toBe([[], 5]);
});

it('refuses a request by anyone but an administrator in force, or for oneself', function () {
    $officer = rlgStaff('Officer Rlg', 'case_officer');
    $former = rlgStaff('Former Admin Rlg');
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from, valid_to) VALUES (?, 'administrator', 'region', ?, ?, '2020-01-01', '2021-01-01')",
        [$former->id, $this->granter, $this->approver]);
    $disabled = rlgStaff('Disabled Admin Rlg', 'administrator');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled->id]);

    foreach ([$officer, $former, $disabled] as $user) {
        expect(rlgRun(fn () => rlgThrown(fn () => rlgRequest($user, $this->joiner->id))))->toBeInstanceOf(RoleChangeRefused::class);
    }
    expect(rlgRun(fn () => rlgThrown(fn () => rlgRequest($this->adminA, $this->adminA->id))))->toBeInstanceOf(RoleChangeRefused::class)
        ->and(rlgRun(fn () => DB::select('SELECT access.staff_administers() AS a')[0]->a))->toBeFalse();
});

it('lets neither the requester nor the person decide', function () {
    $thrown = rlgRun(function () {
        $forAdmin = rlgRequest($this->adminA, $this->adminB->id, 'auditor', 'region', null);
        $forJoiner = rlgRequest($this->adminA, $this->joiner->id);
        $adminC = rlgStaffInTx('Admin C Rlg');
        $officer = rlgStaffInTx('Officer Decides Rlg', 'case_officer');

        return [
            rlgThrown(fn () => rlgApprove($officer, $forJoiner)),
            rlgThrown(fn () => rlgApprove($this->adminA, $forJoiner)),
            rlgThrown(fn () => rlgApprove($this->adminB, $forAdmin)),
            rlgApprove($adminC, $forAdmin),
        ];
    });

    expect($thrown[0])->toBeInstanceOf(RoleChangeRefused::class)
        ->and($thrown[1])->toBeInstanceOf(RoleChangeRefused::class)
        ->and($thrown[2])->toBeInstanceOf(RoleChangeRefused::class)
        ->and($thrown[3])->toBeString();
});

/** A staff member made inside the current transaction (as the superuser would have), an administrator unless $role says otherwise. */
function rlgStaffInTx(string $name, ?string $role = 'administrator'): StaffUser
{
    return rlgAsOwner(fn () => rlgStaff($name, $role));
}

/**
 * $callback as the test's superuser, then back to gms_staff.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function rlgAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_staff');
    }
}

it('needs a fresh step-up for each change, for that change', function () {
    $thrown = rlgRun(function () {
        rlgActAs($this->adminA, null);
        $request = rlgThrown(fn () => app(RequestRole::class)->handle($this->adminA, $this->joiner->id, 'case_officer', 'office', $this->office, null, RLG_REASON));
        rlgActAs($this->adminA, DecideRoleRequest::STEP_UP_ACTION);
        $wrong = rlgThrown(fn () => app(RequestRole::class)->handle($this->adminA, $this->joiner->id, 'case_officer', 'office', $this->office, null, RLG_REASON));
        $id = rlgRequest($this->adminA, $this->joiner->id);
        rlgActAs($this->adminB, null);
        $decide = rlgThrown(fn () => app(DecideRoleRequest::class)->handle($this->adminB, $id, true));
        $made = rlgApprove($this->adminB, $id);
        rlgActAs($this->adminB, null);
        $end = rlgThrown(fn () => app(EndRole::class)->handle($this->adminB, (string) $made, 'Synthetic: leaves the office.'));

        return [$request, $wrong, $decide, $end];
    });

    expect(array_map(fn (?Throwable $e) => $e instanceof StepUpRequired ? $e->action : $e, $thrown))
        ->toBe([RequestRole::STEP_UP_ACTION, RequestRole::STEP_UP_ACTION, DecideRoleRequest::STEP_UP_ACTION, EndRole::STEP_UP_ACTION]);
});

it('refuses a role, scope or reason it cannot take', function () {
    $try = fn (string $role, string $kind, ?string $scopeId, ?string $locale = null, string $reason = RLG_REASON, ?string $staff = null) => rlgRun(
        fn () => rlgThrown(fn () => rlgRequest($this->adminA, $staff ?? $this->joiner->id, $role, $kind, $scopeId, $locale, $reason)),
    );
    $inactive = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-RLG-C', 'Synthetic office C', false) RETURNING id");
    $closedUnit = (string) DB::scalar("INSERT INTO directory.units (office_id, code, name, active) VALUES (?, 'UNIT-RLG-X', 'Synthetic closed unit', false) RETURNING id", [$this->otherOffice]);
    $unitOfClosed = (string) DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'UNIT-RLG-Y', 'Synthetic unit of a closed office') RETURNING id", [$inactive]);
    $gone = rlgStaff('Gone Rlg');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$gone->id]);

    expect($try('wizard', 'region', null))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('case_officer', 'region', null))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('office_head', 'unit', $this->unit))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('case_officer', 'office', $inactive))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('case_officer', 'unit', $closedUnit))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('case_officer', 'unit', $unitOfClosed))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('case_officer', 'office', $this->unit))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('case_officer', 'unit', $this->office))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('case_officer', 'office', null))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('translator', 'locale', null, null))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('translator', 'locale', null, 'fr'))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('auditor', 'region', $this->office))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('case_officer', 'office', 'office', null, 'Too short'))->toBeInstanceOf(InvalidArgumentException::class)
        ->and($try('case_officer', 'office', 'office', null, RLG_REASON, $gone->id))->toBeInstanceOf(RoleChangeNotFound::class)
        ->and($try('case_officer', 'office', 'office', null, RLG_REASON, (string) DB::scalar('SELECT gen_random_uuid()')))->toBeInstanceOf(RoleChangeNotFound::class)
        ->and($try('case_officer', 'office', 'office'))->toBeNull();
});

it('refuses a role the person holds or is waiting for there, and lets it elsewhere', function () {
    $outcome = rlgRun(function () {
        $first = rlgRequest($this->adminA, $this->joiner->id);
        $waiting = rlgThrown(fn () => rlgRequest($this->adminB, $this->joiner->id));
        $elsewhere = rlgThrown(fn () => rlgRequest($this->adminB, $this->joiner->id, 'case_officer', 'office', $this->otherOffice));
        rlgApprove($this->adminB, $first);
        $held = rlgThrown(fn () => rlgRequest($this->adminB, $this->joiner->id));
        $secondOffice = rlgApprove($this->adminA, (string) DB::scalar('SELECT id FROM access.role_requests WHERE decision IS NULL AND scope_id = ?', [$this->otherOffice]));
        $third = rlgAsOwner(fn () => (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RLG-D', 'Synthetic office D') RETURNING id"));
        $thirdOffice = rlgThrown(fn () => rlgRequest($this->adminB, $this->joiner->id, 'case_officer', 'office', $third));
        rlgAsOwner(fn () => DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from, valid_to) VALUES (?, 'supervisor', 'unit', ?, ?, ?, '2020-01-01', '2021-01-01')",
            [$this->joiner->id, $this->unit, $this->granter, $this->approver]));
        $endedBefore = rlgThrown(fn () => rlgRequest($this->adminB, $this->joiner->id, 'supervisor', 'unit', $this->unit));

        return [$waiting, $elsewhere, $held, $secondOffice, $thirdOffice, $endedBefore];
    });

    expect($outcome[0])->toBeInstanceOf(RoleChangeNotAllowed::class)
        ->and($outcome[1])->toBeNull()
        ->and($outcome[2])->toBeInstanceOf(RoleChangeNotAllowed::class)
        ->and($outcome[3])->toBeString()
        ->and($outcome[4])->toBeNull()
        ->and($outcome[5])->toBeNull();
});

it('does not approve for someone who left or already got the role', function () {
    $outcome = rlgRun(function () {
        $left = rlgRequest($this->adminA, $this->joiner->id);
        $twice = rlgRequest($this->adminA, $this->joiner->id, 'case_officer', 'office', $this->otherOffice);
        DB::statement('RESET ROLE');
        DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?)",
            [$this->joiner->id, $this->otherOffice, $this->granter, $this->approver]);
        DB::statement('SET LOCAL ROLE gms_staff');
        $already = rlgThrown(fn () => rlgApprove($this->adminB, $twice));
        DB::statement('RESET ROLE');
        DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$this->joiner->id]);
        DB::statement('SET LOCAL ROLE gms_staff');

        return [$already, rlgThrown(fn () => rlgApprove($this->adminB, $left)), DB::scalar('SELECT count(*) FROM access.role_requests WHERE decision IS NULL')];
    });

    expect($outcome[0])->toBeInstanceOf(RoleChangeNotAllowed::class)
        ->and($outcome[1])->toBeInstanceOf(RoleChangeNotAllowed::class)
        ->and($outcome[2])->toBe(2);
});

it('rejects a request with a reason, and decides each request once', function () {
    $outcome = rlgRun(function () {
        $id = rlgRequest($this->adminA, $this->joiner->id);
        rlgActAs($this->adminB, DecideRoleRequest::STEP_UP_ACTION);
        $noReason = rlgThrown(fn () => app(DecideRoleRequest::class)->handle($this->adminB, $id, false, '  '));
        $blankCode = rlgThrown(fn () => DB::transaction(fn () => DB::select('SELECT access.decide_role_request(?, false, ?, NULL)', [$id, '  '])));
        $made = app(DecideRoleRequest::class)->handle($this->adminB, $id, false, '  Synthetic: wrong office for this person.  ');

        return [
            $noReason,
            $made,
            DB::selectOne('SELECT decision, decided_by, decision_reason, assignment_id FROM access.role_requests WHERE id = ?', [$id]),
            rlgAsOwner(fn () => DB::select("SELECT action, data->>'assignment_id' AS assignment FROM audit.events WHERE action LIKE 'access.role_%' AND action <> 'access.role_requested'")),
            rlgThrown(fn () => rlgApprove($this->adminB, $id)),
            rlgThrown(fn () => rlgApprove($this->adminB, (string) DB::scalar('SELECT gen_random_uuid()'))),
            DB::scalar('SELECT count(*) FROM access.role_assignments WHERE staff_user_id = ?', [$this->joiner->id]),
            $blankCode,
            rlgThrown(fn () => rlgRequest($this->adminA, $this->joiner->id)),
        ];
    });

    expect($outcome[0])->toBeInstanceOf(InvalidArgumentException::class)
        ->and($outcome[1])->toBeNull()
        ->and($outcome[2])->toEqual((object) ['decision' => 'rejected', 'decided_by' => $this->adminB->id, 'decision_reason' => 'Synthetic: wrong office for this person.', 'assignment_id' => null])
        ->and($outcome[3])->toEqual([(object) ['action' => 'access.role_request_rejected', 'assignment' => null]])
        ->and($outcome[4])->toBeInstanceOf(RoleChangeNotFound::class)
        ->and($outcome[5])->toBeInstanceOf(RoleChangeNotFound::class)
        ->and($outcome[6])->toBe(0)
        ->and($outcome[7])->toBeInstanceOf(QueryException::class)
        ->and($outcome[7]->getCode())->toBe('22023')
        ->and($outcome[8])->toBeNull();
});

it('ends a role now, with its scope and the person\'s sessions', function () {
    $outcome = rlgRun(function () {
        $officer = rlgApprove($this->adminB, rlgRequest($this->adminA, $this->joiner->id));
        rlgApprove($this->adminA, rlgRequest($this->adminB, $this->joiner->id, 'supervisor', 'unit', $this->unit));
        $before = [rlgScopes($this->joiner->id), DB::scalar('SELECT sessions_valid_after FROM access.staff_users WHERE id = ?', [$this->joiner->id])];
        rlgActAs($this->adminA, EndRole::STEP_UP_ACTION);
        app(EndRole::class)->handle($this->adminA, (string) $officer, '  Synthetic: moves to another office.  ', '192.0.2.20');

        return [
            $before,
            rlgScopes($this->joiner->id),
            DB::scalar('SELECT sessions_valid_after > ?::timestamptz FROM access.staff_users WHERE id = ?', [$before[1], $this->joiner->id]),
            DB::selectOne('SELECT valid_to IS NOT NULL AS ended, valid_to > valid_from AS after FROM access.role_assignments WHERE id = ?', [$officer]),
            DB::selectOne('SELECT ended_by, reason, ended_at = (SELECT valid_to FROM access.role_assignments WHERE id = ?) AS same FROM access.role_ends WHERE assignment_id = ?', [$officer, $officer]),
            DB::selectOne("SELECT actor_ref, subject, source_ip::text AS ip, data->>'role' AS role FROM audit.events WHERE action = 'access.role_ended'"),
            rlgThrown(fn () => rlgEnd($this->adminB, (string) $officer)),
        ];
    });

    expect($outcome[0][0])->toEqualCanonicalizing([$this->office, $this->otherOffice])
        ->and($outcome[1])->toBe([$this->otherOffice])
        ->and($outcome[2])->toBeTrue()
        ->and($outcome[3])->toEqual((object) ['ended' => true, 'after' => true])
        ->and($outcome[4])->toEqual((object) ['ended_by' => $this->adminA->id, 'reason' => 'Synthetic: moves to another office.', 'same' => true])
        ->and($outcome[5]->actor_ref)->toBe($this->adminA->id)
        ->and($outcome[5]->subject)->toStartWith('access.role_assignments:')
        ->and($outcome[5]->ip)->toBe('192.0.2.20/32')
        ->and($outcome[5]->role)->toBe('case_officer')
        ->and($outcome[6])->toBeInstanceOf(RoleChangeNotFound::class);
});

function rlgEnd(StaffUser $by, string $assignmentId, string $reason = 'Synthetic: leaves the office.'): void
{
    rlgActAs($by, EndRole::STEP_UP_ACTION);
    app(EndRole::class)->handle($by, $assignmentId, $reason);
}

it('ends a role only for an administrator, and only one in force', function () {
    $officer = rlgStaff('Officer Two Rlg', 'case_officer');
    $assignment = (string) DB::scalar('SELECT id FROM access.role_assignments WHERE staff_user_id = ?', [$officer->id]);
    $future = (string) DB::scalar("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from) VALUES (?, 'auditor', 'region', ?, ?, now() + interval '1 day') RETURNING id",
        [$officer->id, $this->granter, $this->approver]);

    $outcome = rlgRun(fn () => [
        rlgThrown(fn () => rlgEnd($officer, $assignment)),
        rlgThrown(fn () => rlgEnd($this->adminA, $assignment, 'Too short')),
        rlgThrown(fn () => rlgEnd($this->adminA, $future)),
        rlgThrown(fn () => rlgEnd($this->adminA, $assignment)),
        rlgScopes($officer->id),
    ]);

    expect($outcome[0])->toBeInstanceOf(RoleChangeRefused::class)
        ->and($outcome[1])->toBeInstanceOf(InvalidArgumentException::class)
        ->and($outcome[2])->toBeInstanceOf(RoleChangeNotFound::class)
        ->and($outcome[3])->toBeNull()
        ->and($outcome[4])->toBe([]);
});

it('lists the pending requests first, oldest first, to administrators only', function () {
    $outcome = rlgRun(function () {
        $second = rlgStaffInTx('Second Joiner Rlg', null);
        $decided = rlgRequest($this->adminA, $this->joiner->id, 'auditor', 'region', null);
        rlgApprove($this->adminB, $decided);
        $older = rlgRequest($this->adminA, $this->joiner->id);
        DB::statement('RESET ROLE');
        DB::update("UPDATE access.role_requests SET requested_at = now() - interval '1 hour' WHERE id = ?", [$older]);
        DB::statement('SET LOCAL ROLE gms_staff');
        $newer = rlgRequest($this->adminB, $second->id);
        $officer = rlgStaffInTx('Officer Three Rlg', 'case_officer');
        rlgEnd($this->adminA, (string) DB::scalar('SELECT assignment_id FROM access.role_requests WHERE id = ?', [$decided]));
        $endsSeen = (int) DB::scalar('SELECT count(*) FROM access.role_ends');
        rlgActAs($officer, null);

        return [
            [$older, $newer, $decided],
            app(ListRoleRequests::class)->handle($this->adminB),
            app(ListRoleRequests::class)->handle($this->adminB, 1),
            rlgThrown(fn () => app(ListRoleRequests::class)->handle($officer)),
            DB::scalar('SELECT count(*) FROM access.role_requests'),
            DB::scalar('SELECT count(*) FROM access.role_ends'),
            DB::scalar('SELECT count(*) FROM access.role_catalogue'),
            $endsSeen,
        ];
    });

    expect(array_column($outcome[1], 'id'))->toBe($outcome[0])
        ->and($outcome[1][0])->toMatchArray(['staff_user_id' => $this->joiner->id, 'staff_name' => 'Joiner Rlg', 'role' => 'case_officer',
            'scope_kind' => 'office', 'scope_id' => $this->office, 'scope_locale' => null, 'reason' => RLG_REASON,
            'requested_by' => $this->adminA->id, 'requested_by_name' => 'Admin A Rlg', 'decision' => null, 'assignment_id' => null])
        ->and($outcome[1][2])->toMatchArray(['decision' => 'approved', 'decided_by' => $this->adminB->id])
        ->and($outcome[1][2]['assignment_id'])->toBeString()
        ->and(array_column($outcome[2], 'id'))->toBe([$outcome[0][0]])
        ->and($outcome[3])->toBeInstanceOf(RoleChangeRefused::class)
        ->and($outcome[4])->toBe(0)
        ->and($outcome[5])->toBe(0)
        ->and($outcome[6])->toBe(16)
        ->and($outcome[7])->toBe(1)
        ->and(fn () => app(ListRoleRequests::class)->handle($this->adminA, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(ListRoleRequests::class)->handle($this->adminA, ListRoleRequests::MAX_ROWS + 1))->toThrow(InvalidArgumentException::class);
});

it('lets staff run only the three entry points, and nobody the scope refresh', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);

    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit'] as $role) {
        foreach (['access.request_role(uuid, text, text, uuid, text, text, inet)', 'access.decide_role_request(uuid, boolean, text, inet)',
            'access.end_role(uuid, text, inet)', 'access.staff_administers()'] as $function) {
            expect($can($role, $function))->toBe($role === 'gms_staff', "{$role} {$function}");
        }
        expect($can($role, 'access.refresh_staff_scopes(uuid)'))->toBeFalse($role);
        foreach (['access.role_requests', 'access.role_ends', 'access.role_catalogue'] as $table) {
            expect(DB::scalar("SELECT has_table_privilege(?, ?, 'INSERT, UPDATE, DELETE, TRUNCATE')", [$role, $table]))->toBeFalse("{$role} {$table}");
        }
    }
});

it('refuses a request row that breaks the four-eyes rules', function () {
    $grant = fn (string $staff) => (string) DB::scalar("INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at) VALUES (?, 'access.role_request', now(), now() + interval '5 minutes') RETURNING id", [$staff]);
    $insert = function (string $columns, array $values): string {
        try {
            DB::transaction(fn () => DB::insert("INSERT INTO access.role_requests ({$columns}) VALUES (".implode(', ', array_fill(0, count($values), '?')).')', $values));

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    };
    $base = 'staff_user_id, role, scope_kind, reason, requested_by, request_step_up_id';
    $a = $this->adminA->id;
    $j = $this->joiner->id;
    $b = $this->adminB->id;

    expect($insert($base, [$j, 'auditor', 'region', RLG_REASON, $a, $grant($a)]))->toBe('')
        ->and($insert($base, [$a, 'auditor', 'region', RLG_REASON, $a, $grant($a)]))->toBe('23514')
        ->and($insert($base.', decision, decided_by, decided_at, decide_step_up_id, decision_reason', [$j, 'dpo', 'region', RLG_REASON, $a, $grant($a), 'rejected', $a, now(), $grant($a), RLG_REASON]))->toBe('23514')
        ->and($insert($base.', decision, decided_by, decided_at, decide_step_up_id, decision_reason', [$j, 'dpo', 'region', RLG_REASON, $a, $grant($a), 'rejected', $j, now(), $grant($j), RLG_REASON]))->toBe('23514')
        ->and($insert($base.', decision, decided_by, decided_at, decide_step_up_id', [$j, 'dpo', 'region', RLG_REASON, $a, $grant($a), 'rejected', $b, now(), $grant($b)]))->toBe('23514')
        ->and($insert($base.', decision, decided_by, decided_at, decide_step_up_id, decision_reason', [$j, 'dpo', 'region', RLG_REASON, $a, $grant($a), 'rejected', $b, now(), $grant($b), RLG_REASON]))->toBe('')
        ->and($insert($base.', decision, decided_by, decided_at, decide_step_up_id', [$j, 'content_owner', 'region', RLG_REASON, $a, $grant($a), 'approved', $b, now(), $grant($b)]))->toBe('23514')
        ->and($insert($base.', decision, decided_by, decide_step_up_id, decision_reason', [$j, 'content_owner', 'region', RLG_REASON, $a, $grant($a), 'rejected', $b, $grant($b), RLG_REASON]))->toBe('23514')
        ->and($insert($base.', decision, decided_by, decided_at, decision_reason', [$j, 'content_owner', 'region', RLG_REASON, $a, $grant($a), 'rejected', $b, now(), RLG_REASON]))->toBe('23514')
        ->and($insert($base.', decision, decided_by, decision_reason', [$j, 'content_owner', 'region', RLG_REASON, $a, $grant($a), 'rejected', $b, RLG_REASON]))->toBe('23514')
        ->and($insert($base.', scope_id', [$j, 'case_officer', 'region', RLG_REASON, $a, $grant($a), $this->office]))->toBe('23514')
        ->and($insert($base.', scope_locale', [$j, 'case_officer', 'region', RLG_REASON, $a, $grant($a), 'am']))->toBe('23514')
        ->and($insert($base, [$j, 'case_officer', 'office', RLG_REASON, $a, $grant($a)]))->toBe('23514')
        ->and($insert($base, [$j, 'translator', 'locale', RLG_REASON, $a, $grant($a)]))->toBe('23514');
});
