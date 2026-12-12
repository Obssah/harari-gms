<?php

use App\Actions\Cases\CorrectiveActions;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\CorrectiveActionNotFound;
use App\Domain\Cases\CorrectiveActionRefused;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Corrective actions, part b of screen C16 (issue #309; FM-082; Q115), run as
| gms_staff so RLS and the exclusion set apply. Synthetic staff, offices,
| cases and codes only.
*/

const CRA_DETAILS = 'Synthetic: publish the opening hours at the counter and online.';

/** A staff member with one role in force, scoped to one office or to the region (null). */
function craStaff(string $name, string $role, ?string $office): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** A case under investigation at $office whose current root cause is $code (none when null). */
function craCase(string $reference, string $office, ?string $code = 'late_service'): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    if ($code !== null) {
        craTagDirect($id, $code);
    }

    return $id;
}

function craTagDirect(string $caseId, string $code): void
{
    DB::insert(
        "INSERT INTO cases.root_cause_tags (case_id, code, tagged_by, tagged_role) VALUES (?, ?, ?, 'case_officer')",
        [$caseId, $code, test()->owner->id],
    );
}

/** Runs $callback as gms_staff, as the staff site does, keeping what it writes. */
function craAsStaff(Closure $callback): mixed
{
    DB::statement('SET ROLE gms_staff');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function craToday(int $days = 0): string
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->addDays($days)->toDateString();
}

function craOpen(StaffUser $by, ?string $office = null, string $code = 'late_service', string $title = 'Synthetic: publish opening hours', string $details = CRA_DETAILS, ?string $owner = null, ?string $due = null): string
{
    return craAsStaff(fn (): string => app(CorrectiveActions::class)->open(
        $by, $office ?? test()->officeA, $code, $title, $details, $owner ?? test()->owner->id, $due ?? craToday(30), '192.0.2.73',
    ));
}

function craChange(StaffUser $by, string $action, ?string $owner = null, ?string $due = null): void
{
    craAsStaff(fn () => app(CorrectiveActions::class)->change($by, $action, $owner, $due, '192.0.2.73'));
}

function craLink(StaffUser $by, string $action, string $case): void
{
    craAsStaff(fn () => app(CorrectiveActions::class)->link($by, $action, $case, '192.0.2.73'));
}

function craClose(StaffUser $by, string $action, string $as = 'done', string $outcome = 'Synthetic: the hours are now posted.'): void
{
    craAsStaff(fn () => app(CorrectiveActions::class)->close($by, $action, $as, $outcome, '192.0.2.73'));
}

/** @return list<array<string, mixed>> */
function craList(StaffUser $by, bool $openOnly = false): array
{
    return craAsStaff(fn (): array => app(CorrectiveActions::class)->list($by, $openOnly));
}

/** @return list<array<string, mixed>> */
function craCases(StaffUser $by, string $action): array
{
    return craAsStaff(fn (): array => app(CorrectiveActions::class)->cases($by, $action));
}

function craThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** @return list<object> the audit events about the action, oldest first */
function craEvents(string $action): array
{
    return DB::select(
        'SELECT actor_ref, actor_role, action, case_id, data, host(source_ip) AS ip FROM audit.events WHERE subject = ? ORDER BY id',
        ['cases.corrective_actions:'.$action],
    );
}

function craExpectThrown(?Throwable $e, string $class, string $message): void
{
    expect($e)->toBeInstanceOf($class)
        ->and($e?->getMessage())->toBe($message);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cra');
    $this->approver = $this->staff('Approver Cra');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CRA-A', 'Synthetic office A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CRA-B', 'Synthetic office B') RETURNING id");
    $this->owner = craStaff('Owner Cra', 'case_officer', $this->officeA);
    $this->colleague = craStaff('Colleague Cra', 'case_officer', $this->officeA);
    $this->supervisor = craStaff('Supervisor Cra', 'supervisor', $this->officeA);
    $this->head = craStaff('Office Head Cra', 'office_head', $this->officeA);
    $this->otherSupervisor = craStaff('Other Supervisor Cra', 'supervisor', $this->officeB);
    $this->regional = craStaff('Regional Supervisor Cra', 'supervisor', null);
    DB::insert("INSERT INTO config.root_causes (code, kind, label) VALUES
        ('late_service', 'service', 'Synthetic: the service came late'),
        ('unclear_rule', 'regulation', 'Synthetic: the rule is unclear')");
    $this->case = craCase('HR-2026-CRA01', $this->officeA);
    $this->actions = app(CorrectiveActions::class);
});

it('lets a supervisor of the office open an action, on the audit chain without the texts', function () {
    $id = craOpen($this->supervisor, title: '  Synthetic: publish opening hours  ', details: "\n ".CRA_DETAILS." \t");

    $row = DB::selectOne('SELECT * FROM cases.corrective_actions WHERE id = ?', [$id]);
    expect($row->office_id)->toBe($this->officeA)
        ->and($row->root_cause_code)->toBe('late_service')
        ->and($row->title)->toBe('Synthetic: publish opening hours')
        ->and($row->details)->toBe(CRA_DETAILS)
        ->and($row->owner_id)->toBe($this->owner->id)
        ->and($row->due_on)->toBe(craToday(30))
        ->and($row->status)->toBe('open')
        ->and($row->outcome)->toBeNull()
        ->and($row->opened_by)->toBe($this->supervisor->id)
        ->and($row->closed_by)->toBeNull()
        ->and($row->closed_at)->toBeNull();

    $events = craEvents($id);
    expect($events)->toHaveCount(1)
        ->and($events[0]->actor_ref)->toBe($this->supervisor->id)
        ->and($events[0]->actor_role)->toBe('supervisor')
        ->and($events[0]->action)->toBe('corrective_action.opened')
        ->and($events[0]->case_id)->toBeNull()
        ->and($events[0]->ip)->toBe('192.0.2.73')
        ->and(json_decode($events[0]->data, true))->toBe([
            'due_on' => craToday(30), 'owner_id' => $this->owner->id, 'office_id' => $this->officeA, 'root_cause' => 'late_service',
        ]);
});

it('lets an office head or a regional supervisor open one, due today at the earliest', function () {
    $a = craOpen($this->head, due: craToday());
    $b = craOpen($this->regional, office: $this->officeB, owner: $this->regional->id);

    expect(craEvents($a)[0]->actor_role)->toBe('office_head')
        ->and(DB::scalar('SELECT office_id FROM cases.corrective_actions WHERE id = ?', [$b]))->toBe($this->officeB);
});

it('lets only a supervisor or office head in force, of that office, open one', function () {
    $ended = craStaff('Ended Supervisor Cra', 'supervisor', $this->officeA);
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$ended->id]);
    $disabled = craStaff('Disabled Supervisor Cra', 'supervisor', $this->officeA);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled->id]);

    foreach ([$this->owner, $this->otherSupervisor, $ended, $disabled] as $who) {
        craExpectThrown(craThrown(fn () => craOpen($who)), CorrectiveActionRefused::class, 'Corrective actions are managed by a supervisor or office head of that office.');
    }
    expect(DB::scalar('SELECT count(*) FROM cases.corrective_actions'))->toBe(0);
});

it('opens an action only for an active office', function () {
    DB::update('UPDATE directory.offices SET active = false WHERE id = ?', [$this->officeB]);

    foreach ([$this->officeB, '00000000-0000-7000-8000-00000000dead', 'not-a-uuid'] as $office) {
        craExpectThrown(craThrown(fn () => craOpen($this->regional, office: $office, owner: $this->regional->id)), CorrectiveActionNotFound::class, 'No office has that id.');
    }
});

it('opens an action only for an active root cause', function () {
    DB::update("UPDATE config.root_causes SET active = false WHERE code = 'unclear_rule'");

    foreach (['unclear_rule', 'no_such_code'] as $code) {
        craExpectThrown(craThrown(fn () => craOpen($this->supervisor, code: $code)), InvalidArgumentException::class, 'Choose an active root cause from the list.');
    }
});

it('gives the action only an owner in force who works for the office', function () {
    $endedOwner = craStaff('Ended Owner Cra', 'case_officer', $this->officeA);
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$endedOwner->id]);
    $disabledOwner = craStaff('Disabled Owner Cra', 'case_officer', $this->officeA);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabledOwner->id]);
    $elsewhere = craStaff('Elsewhere Owner Cra', 'case_officer', $this->officeB);
    $noScope = $this->staff('No Scope Cra');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?)",
        [$noScope, $this->officeA, $this->granter, $this->approver],
    );

    foreach ([$endedOwner->id, $disabledOwner->id, $elsewhere->id, $noScope, '00000000-0000-7000-8000-00000000dead', 'not-a-uuid'] as $owner) {
        craExpectThrown(craThrown(fn () => craOpen($this->supervisor, owner: $owner)), InvalidArgumentException::class, 'The owner must be active staff who work for that office.');
    }

    // a regional scope covers the office
    expect(craOpen($this->supervisor, owner: $this->regional->id))->toBeString();
});

it('refuses a due date in the past', function () {
    craExpectThrown(craThrown(fn () => craOpen($this->supervisor, due: craToday(-1))), InvalidArgumentException::class, 'The due date cannot be in the past.');
});

it('refuses a bad title or details', function (string $title, string $details) {
    $e = craThrown(fn () => craOpen($this->supervisor, title: $title, details: $details));

    expect($e)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($e?->getMessage())->toBe('An action needs a title of 5 to 200 characters, details of 10 to 2000, and a valid due date; an outcome needs 10 to 2000 characters.')
        ->and($e?->getPrevious())->toBeInstanceOf(QueryException::class);
})->with([
    'a short title' => ['abcd', CRA_DETAILS],
    'a long title' => [str_repeat('t', 201), CRA_DETAILS],
    'short details' => ['Synthetic: a title', '   123456789  '],
    'long details' => ['Synthetic: a title', str_repeat('d', 2001)],
]);

it('takes the shortest and longest title and details', function () {
    craOpen($this->supervisor, title: 'abcde', details: '1234567890');
    craOpen($this->supervisor, title: str_repeat('t', 200), details: str_repeat('d', 2000));

    expect(DB::scalar('SELECT count(*) FROM cases.corrective_actions'))->toBe(2);
});

it('refuses a due date that is not a date', function () {
    expect(fn () => craOpen($this->supervisor, due: 'soon'))->toThrow(InvalidArgumentException::class);
});

it('lists the actions of the offices the person covers, open ones first, soonest due', function () {
    $later = craOpen($this->supervisor, title: 'Synthetic: later action', due: craToday(40));
    $sooner = craOpen($this->supervisor, title: 'Synthetic: sooner action', due: craToday(10));
    $overdue = craOpen($this->supervisor, title: 'Synthetic: overdue action', due: craToday(5));
    DB::update('UPDATE cases.corrective_actions SET due_on = ?::date WHERE id = ?', [craToday(-3), $overdue]);
    $closedFirst = craOpen($this->supervisor, title: 'Synthetic: closed first');
    DB::update('UPDATE cases.corrective_actions SET due_on = ?::date WHERE id = ?', [craToday(-3), $closedFirst]);
    craClose($this->supervisor, $closedFirst);
    $closedSecond = craOpen($this->supervisor, title: 'Synthetic: closed second');
    craClose($this->supervisor, $closedSecond, 'dropped');
    $elsewhere = craOpen($this->regional, office: $this->officeB, owner: $this->regional->id, title: 'Synthetic: elsewhere');
    craLink($this->owner, $sooner, $this->case);

    $list = craList($this->colleague);
    expect(array_column($list, 'id'))->toBe([$overdue, $sooner, $later, $closedSecond, $closedFirst])
        ->and(array_column($list, 'overdue'))->toBe([true, false, false, false, false])
        ->and(array_column($list, 'status'))->toBe(['open', 'open', 'open', 'dropped', 'done'])
        ->and(array_column($list, 'cases'))->toBe([0, 1, 0, 0, 0])
        ->and($list[1])->toMatchArray([
            'office_id' => $this->officeA, 'office_name' => 'Synthetic office A', 'root_cause_code' => 'late_service',
            'root_cause_label' => 'Synthetic: the service came late', 'title' => 'Synthetic: sooner action', 'details' => CRA_DETAILS,
            'owner_id' => $this->owner->id, 'due_on' => craToday(10), 'outcome' => null, 'opened_by' => $this->supervisor->id,
            'closed_by' => null, 'closed_at' => null,
        ])
        ->and(array_column(craList($this->colleague, true), 'id'))->toBe([$overdue, $sooner, $later])
        ->and(array_column(craList($this->otherSupervisor), 'id'))->toBe([$elsewhere])
        ->and(craList($this->regional))->toHaveCount(6);
});

it('lets a manager give an open action another owner or due date', function () {
    $id = craOpen($this->supervisor);
    craChange($this->head, $id, $this->colleague->id, craToday(60));
    craChange($this->supervisor, $id, null, craToday());
    craChange($this->supervisor, $id, $this->owner->id);

    $row = DB::selectOne('SELECT owner_id, due_on FROM cases.corrective_actions WHERE id = ?', [$id]);
    expect($row->owner_id)->toBe($this->owner->id)
        ->and($row->due_on)->toBe(craToday());

    $events = craEvents($id);
    expect(array_column($events, 'action'))->toBe(['corrective_action.opened', 'corrective_action.changed', 'corrective_action.changed', 'corrective_action.changed'])
        ->and($events[1]->actor_role)->toBe('office_head')
        ->and(json_decode($events[1]->data, true))->toBe(['changes' => [
            'due_on' => [craToday(30), craToday(60)], 'owner_id' => [$this->owner->id, $this->colleague->id],
        ]])
        ->and(json_decode($events[2]->data, true))->toBe(['changes' => ['due_on' => [craToday(60), craToday()]]])
        ->and(json_decode($events[3]->data, true))->toBe(['changes' => ['owner_id' => [$this->colleague->id, $this->owner->id]]]);
});

it('refuses a change that changes nothing or breaks the rules', function () {
    $id = craOpen($this->supervisor);
    $elsewhere = craStaff('Elsewhere Owner Cra', 'case_officer', $this->officeB);

    expect(fn () => craChange($this->supervisor, $id))->toThrow(InvalidArgumentException::class, 'Give a new owner, a new due date, or both.');
    craExpectThrown(craThrown(fn () => craChange($this->supervisor, $id, $this->owner->id, craToday(30))), InvalidArgumentException::class, 'Give a new owner or a new due date.');
    craExpectThrown(craThrown(fn () => craChange($this->supervisor, $id, null, craToday(-1))), InvalidArgumentException::class, 'The due date cannot be in the past.');
    craExpectThrown(craThrown(fn () => craChange($this->supervisor, $id, $elsewhere->id)), InvalidArgumentException::class, 'The owner must be active staff who work for that office.');
    craExpectThrown(craThrown(fn () => craChange($this->supervisor, $id, 'not-a-uuid')), InvalidArgumentException::class, 'The owner must be active staff who work for that office.');
    craExpectThrown(craThrown(fn () => craChange($this->owner, $id, null, craToday(9))), CorrectiveActionRefused::class, 'Corrective actions are managed by a supervisor or office head of that office.');
    foreach ([$id => $this->otherSupervisor, '00000000-0000-7000-8000-00000000dead' => $this->supervisor, 'not-a-uuid' => $this->supervisor] as $action => $who) {
        craExpectThrown(craThrown(fn () => craChange($who, (string) $action, null, craToday(9))), CorrectiveActionNotFound::class, 'No corrective action has that id.');
    }

    craClose($this->supervisor, $id);
    craExpectThrown(craThrown(fn () => craChange($this->supervisor, $id, null, craToday(9))), CorrectiveActionRefused::class, 'This corrective action is closed.');
    expect(craEvents($id))->toHaveCount(2);
});

it('lets the owner or a manager link the cases with the action\'s root cause', function () {
    $id = craOpen($this->supervisor);
    $second = craCase('HR-2026-CRA02', $this->officeA);
    craLink($this->owner, $id, $this->case);
    craLink($this->supervisor, $id, $second);

    $events = craEvents($id);
    expect($events[1]->action)->toBe('corrective_action.case_linked')
        ->and($events[1]->actor_ref)->toBe($this->owner->id)
        ->and($events[1]->actor_role)->toBe('owner')
        ->and($events[1]->case_id)->toBe($this->case)
        ->and($events[1]->ip)->toBe('192.0.2.73')
        ->and(json_decode($events[1]->data, true))->toBe([])
        ->and($events[2]->actor_role)->toBe('supervisor')
        ->and($events[2]->case_id)->toBe($second);

    $cases = craCases($this->colleague, $id);
    expect(array_column($cases, 'reference'))->toBe(['HR-2026-CRA02', 'HR-2026-CRA01'])
        ->and($cases[1]['case_id'])->toBe($this->case)
        ->and($cases[1]['linked_by'])->toBe($this->owner->id)
        ->and($cases[1]['linked_at'])->toBeString()
        ->and(craCases($this->colleague, 'not-a-uuid'))->toBe([]);
});

it('records a manager who owns the action as the manager when linking', function () {
    $id = craOpen($this->head, owner: $this->supervisor->id);
    craLink($this->supervisor, $id, $this->case);

    expect(craEvents($id)[1]->actor_role)->toBe('supervisor');
});

it('links only a case whose current root cause is the action\'s, once', function () {
    $id = craOpen($this->supervisor);
    $other = craCase('HR-2026-CRA03', $this->officeA, 'unclear_rule');
    $retagged = craCase('HR-2026-CRA04', $this->officeA);
    craTagDirect($retagged, 'unclear_rule');
    $untagged = craCase('HR-2026-CRA05', $this->officeA, null);

    foreach ([$other, $retagged, $untagged] as $case) {
        craExpectThrown(craThrown(fn () => craLink($this->owner, $id, $case)), CorrectiveActionRefused::class, 'The case does not have this root cause.');
    }
    craLink($this->owner, $id, $this->case);
    craExpectThrown(craThrown(fn () => craLink($this->supervisor, $id, $this->case)), CorrectiveActionRefused::class, 'The case is already linked to this action.');
    expect(DB::scalar('SELECT count(*) FROM cases.corrective_action_cases'))->toBe(1);
});

it('links only a case the person sees', function () {
    $id = craOpen($this->regional);
    $elsewhere = craCase('HR-2026-CRA06', $this->officeB);
    $excluded = craCase('HR-2026-CRA07', $this->officeA);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$excluded, $this->owner->id]);
    $gone = craCase('HR-2026-CRA08', $this->officeA);
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$gone]);

    foreach ([$elsewhere, $excluded, $gone, '00000000-0000-7000-8000-00000000dead', 'not-a-uuid'] as $case) {
        craExpectThrown(craThrown(fn () => craLink($this->owner, $id, $case)), CaseNotFound::class, 'No such case.');
    }
});

it('lets no one else link a case, nor anyone to a closed action', function () {
    $id = craOpen($this->supervisor);
    $endedOwner = $this->owner;
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$endedOwner->id]);

    foreach ([$this->colleague, $endedOwner] as $who) {
        craExpectThrown(craThrown(fn () => craLink($who, $id, $this->case)), CorrectiveActionRefused::class, 'Corrective actions are managed by a supervisor or office head of that office.');
    }
    foreach ([[$this->otherSupervisor, $id], [$this->supervisor, '00000000-0000-7000-8000-00000000dead'], [$this->supervisor, 'not-a-uuid']] as [$who, $action]) {
        craExpectThrown(craThrown(fn () => craLink($who, $action, $this->case)), CorrectiveActionNotFound::class, 'No corrective action has that id.');
    }

    craClose($this->supervisor, $id);
    craExpectThrown(craThrown(fn () => craLink($this->supervisor, $id, $this->case)), CorrectiveActionRefused::class, 'This corrective action is closed.');
    expect(DB::scalar('SELECT count(*) FROM cases.corrective_action_cases'))->toBe(0);
});

it('lets a manager close an action as done or dropped, with an outcome and whether it was late', function () {
    $done = craOpen($this->supervisor);
    $dropped = craOpen($this->supervisor);
    DB::update('UPDATE cases.corrective_actions SET due_on = ?::date WHERE id = ?', [craToday(-1), $dropped]);
    craClose($this->supervisor, $done, 'done', "  Synthetic: the hours are now posted.\n");
    craClose($this->head, $dropped, 'dropped', 'Synthetic: the office was merged into another.');

    $row = DB::selectOne('SELECT * FROM cases.corrective_actions WHERE id = ?', [$done]);
    expect($row->status)->toBe('done')
        ->and($row->outcome)->toBe('Synthetic: the hours are now posted.')
        ->and($row->closed_by)->toBe($this->supervisor->id)
        ->and($row->closed_at)->not->toBeNull()
        ->and(DB::scalar('SELECT status FROM cases.corrective_actions WHERE id = ?', [$dropped]))->toBe('dropped');

    $events = craEvents($done);
    expect($events[1]->action)->toBe('corrective_action.closed')
        ->and($events[1]->actor_role)->toBe('supervisor')
        ->and($events[1]->ip)->toBe('192.0.2.73')
        ->and(json_decode($events[1]->data, true))->toBe(['late' => false, 'status' => 'done'])
        ->and(craEvents($dropped)[1]->actor_role)->toBe('office_head')
        ->and(json_decode(craEvents($dropped)[1]->data, true))->toBe(['late' => true, 'status' => 'dropped']);
});

it('does not call an action closed on its due date late', function () {
    $id = craOpen($this->supervisor, due: craToday());
    craClose($this->supervisor, $id);

    expect(json_decode(craEvents($id)[1]->data, true))->toBe(['late' => false, 'status' => 'done']);
});

it('closes an action only once, by a manager, with a real outcome', function () {
    $id = craOpen($this->supervisor);

    expect(fn () => craClose($this->supervisor, $id, 'finished'))->toThrow(InvalidArgumentException::class, 'An action closes as done or dropped.');
    craExpectThrown(craThrown(fn () => craClose($this->supervisor, $id, 'done', '  too short ')), InvalidArgumentException::class,
        'An action needs a title of 5 to 200 characters, details of 10 to 2000, and a valid due date; an outcome needs 10 to 2000 characters.');
    craExpectThrown(craThrown(fn () => craClose($this->owner, $id)), CorrectiveActionRefused::class, 'Corrective actions are managed by a supervisor or office head of that office.');
    craExpectThrown(craThrown(fn () => craClose($this->otherSupervisor, $id)), CorrectiveActionNotFound::class, 'No corrective action has that id.');
    craExpectThrown(craThrown(fn () => craClose($this->supervisor, 'not-a-uuid')), CorrectiveActionNotFound::class, 'No corrective action has that id.');

    craClose($this->supervisor, $id);
    craExpectThrown(craThrown(fn () => craClose($this->head, $id, 'dropped')), CorrectiveActionRefused::class, 'This corrective action is closed.');
    expect(DB::scalar('SELECT status FROM cases.corrective_actions WHERE id = ?', [$id]))->toBe('done');
});

it('refuses a closing status the database does not know', function () {
    $id = craOpen($this->supervisor);
    $e = craThrown(fn () => craAsStaff(function () use ($id) {
        DB::select("SELECT set_config('app.staff_id', ?, false)", [$this->supervisor->id]);

        return DB::transaction(fn () => DB::select("SELECT cases.close_corrective_action(?::uuid, 'open', 'Synthetic: an outcome', NULL)", [$id]));
    }));

    expect($e?->getCode())->toBe('22023')
        ->and($e?->getMessage())->toContain('an action closes as done or dropped');
});

it('keeps what an action was opened with, and a closed action whole', function () {
    $id = craOpen($this->supervisor);
    $changes = [
        "office_id = '{$this->officeB}'", "root_cause_code = 'unclear_rule'", "title = 'Synthetic: another title'",
        "details = 'Synthetic: other details here'", "opened_by = '{$this->head->id}'", "opened_at = now() - interval '1 day'",
        "id = '00000000-0000-7000-8000-00000000beef'",
    ];
    foreach ($changes as $set) {
        $e = craThrown(fn () => DB::transaction(fn () => DB::update("UPDATE cases.corrective_actions SET {$set} WHERE id = ?", [$id])));
        expect($e?->getMessage())->toContain('a corrective action keeps what it was opened with');
    }

    // an open action's owner and due date may change
    DB::update('UPDATE cases.corrective_actions SET due_on = due_on + 1 WHERE id = ?', [$id]);
    craClose($this->supervisor, $id);
    $closed = craThrown(fn () => DB::transaction(fn () => DB::update('UPDATE cases.corrective_actions SET due_on = due_on + 1 WHERE id = ?', [$id])));
    $delete = craThrown(fn () => DB::transaction(fn () => DB::delete('DELETE FROM cases.corrective_actions WHERE id = ?', [$id])));
    $truncate = craThrown(fn () => DB::transaction(fn () => DB::statement('TRUNCATE cases.corrective_actions CASCADE')));

    expect($closed?->getMessage())->toContain('a closed one never changes')
        ->and($delete?->getMessage())->toContain('a closed one never changes')
        ->and($truncate?->getMessage())->toContain('append-only');
});

it('refuses an untrimmed title at the table too', function () {
    $e = craThrown(fn () => DB::transaction(fn () => DB::insert(
        "INSERT INTO cases.corrective_actions (office_id, root_cause_code, title, details, owner_id, due_on, opened_by)
         VALUES (?, 'late_service', ' Synthetic: padded title ', ?, ?, current_date, ?)",
        [$this->officeA, CRA_DETAILS, $this->owner->id, $this->supervisor->id],
    )));

    expect($e?->getCode())->toBe('23514');
});

it('refuses deleting an open action', function () {
    $id = craOpen($this->supervisor);
    $e = craThrown(fn () => DB::transaction(fn () => DB::delete('DELETE FROM cases.corrective_actions WHERE id = ?', [$id])));

    expect($e?->getCode())->toBe('55000');
});

it('checks a closed action is whole at the table', function (string $set) {
    $id = craOpen($this->supervisor);
    $e = craThrown(fn () => DB::transaction(fn () => DB::update("UPDATE cases.corrective_actions SET {$set} WHERE id = ?", [$id])));

    expect($e?->getCode())->toBe('23514');
})->with([
    'closed without a time' => ["status = 'done', outcome = 'Synthetic: an outcome', closed_by = opened_by"],
    'closed without a person' => ["status = 'done', outcome = 'Synthetic: an outcome', closed_at = now()"],
    'closed without an outcome' => ["status = 'done', closed_by = opened_by, closed_at = now()"],
    'open with a close time' => ['closed_at = now()'],
    'an unknown status' => ["status = 'paused', outcome = 'Synthetic: an outcome', closed_by = opened_by, closed_at = now()"],
    'closed with nothing else' => ["status = 'done'"],
    'open with all the closing parts' => ["outcome = 'Synthetic: an outcome', closed_by = opened_by, closed_at = now()"],
]);

it('keeps the links append-only and shows them only with both sides visible', function () {
    $id = craOpen($this->regional);
    craLink($this->regional, $id, $this->case);
    $excluded = craStaff('Excluded Cra', 'supervisor', $this->officeA);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    $update = craThrown(fn () => DB::transaction(fn () => DB::update('UPDATE cases.corrective_action_cases SET linked_at = now() WHERE action_id = ?', [$id])));
    $delete = craThrown(fn () => DB::transaction(fn () => DB::delete('DELETE FROM cases.corrective_action_cases WHERE action_id = ?', [$id])));
    $truncate = craThrown(fn () => DB::transaction(fn () => DB::statement('TRUNCATE cases.corrective_action_cases')));

    expect($update?->getMessage())->toContain('append-only')
        ->and($delete?->getMessage())->toContain('append-only')
        ->and($truncate?->getMessage())->toContain('append-only')
        ->and(craCases($this->supervisor, $id))->toHaveCount(1)
        ->and(craCases($excluded, $id))->toBe([])
        ->and(craCases($this->otherSupervisor, $id))->toBe([]);

    // the link rows themselves, read directly under RLS
    $links = fn (StaffUser $who): int => (int) craAsStaff(function () use ($who): mixed {
        DB::select("SELECT set_config('app.staff_id', ?, false)", [$who->id]);

        return DB::scalar('SELECT count(*) FROM cases.corrective_action_cases');
    });
    $elsewhere = craOpen($this->regional, office: $this->officeB, owner: $this->regional->id);
    craLink($this->regional, $elsewhere, craCase('HR-2026-CRA09', $this->officeA));

    expect($links($this->regional))->toBe(2)
        ->and($links($this->supervisor))->toBe(1)
        ->and($links($excluded))->toBe(0)
        ->and($links($this->otherSupervisor))->toBe(0);
});

it('grants the functions to staff only, and the helpers to no one', function () {
    foreach ([
        'cases.open_corrective_action(uuid, text, text, text, uuid, date, inet)',
        'cases.change_corrective_action(uuid, uuid, date, inet)',
        'cases.link_corrective_action_case(uuid, uuid, inet)',
        'cases.close_corrective_action(uuid, text, text, inet)',
        'cases.staff_covers_office(uuid)',
    ] as $fn) {
        expect(DB::scalar("SELECT has_function_privilege('gms_staff', ?, 'EXECUTE')", [$fn]))->toBeTrue()
            ->and(DB::scalar("SELECT has_function_privilege('gms_citizen', ?, 'EXECUTE')", [$fn]))->toBeFalse();
    }
    foreach (['cases.corrective_action_manager(uuid)', 'cases.corrective_owner_ok(uuid, uuid)', 'cases.corrective_action_for_update(uuid)'] as $fn) {
        expect(DB::scalar("SELECT has_function_privilege('gms_staff', ?, 'EXECUTE')", [$fn]))->toBeFalse();
    }
    expect(DB::scalar("SELECT has_table_privilege('gms_staff', 'cases.corrective_actions', 'INSERT')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_table_privilege('gms_staff', 'cases.corrective_actions', 'UPDATE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_table_privilege('gms_citizen', 'cases.corrective_actions', 'SELECT')"))->toBeFalse();
});
