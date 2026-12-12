<?php

use App\Actions\Cases\TagRootCause;
use App\Actions\Config\RootCauseList;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\QueueNotAllowed;
use App\Domain\Cases\RootCauseTagRefused;
use App\Domain\Config\RootCauseChangeRefused;
use App\Domain\Config\RootCauseCodeTaken;
use App\Domain\Config\RootCauseNotFound;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Root causes, part a: the list and tagging a case (staff-console-map.md
| C16; FM-082; F40; issue #307; Q114), run as gms_staff so RLS and the
| exclusion set apply. Synthetic staff, cases and codes only.
*/

const RCS_OFFICE = '00000000-0000-7000-8000-0000000007c1';
const RCS_OTHER_OFFICE = '00000000-0000-7000-8000-0000000007c2';

/** A staff member with one role in force, scoped to one office, the region (null) or the independent queue. */
function rcsStaff(string $name, string $role, ?string $office = RCS_OFFICE, bool $independent = false): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $independent ? 'independent_queue' : ($office === null ? 'region' : 'office'), $independent ? null : $office, test()->granter, test()->approver],
    );
    if (! $independent) {
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);
    }

    return StaffUser::query()->findOrFail($id);
}

/** A case in $state, led by $office. */
function rcsCase(string $reference, string $state = 'investigation', string $office = RCS_OFFICE, string $sensitivity = 'normal'): string
{
    $id = test()->case($reference, $office, $sensitivity);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = ?, closure_reason = CASE WHEN ? = 'closed' THEN 'withdrawn' END,
            closed_at = CASE WHEN ? = 'closed' THEN now() END WHERE id = ?",
        [$state, $state, $state, $id],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** Runs $callback as gms_staff, as the staff site does, keeping what it writes. */
function rcsAsStaff(Closure $callback): mixed
{
    DB::statement('SET ROLE gms_staff');
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function rcsAdd(StaffUser $by, string $code, string $kind = 'service', string $label = 'Synthetic: the service was late'): void
{
    rcsAsStaff(fn () => app(RootCauseList::class)->add($by, $code, $kind, $label));
}

/** @param array<string, string|bool> $changes */
function rcsChange(StaffUser $by, string $code, array $changes): void
{
    rcsAsStaff(fn () => app(RootCauseList::class)->change($by, $code, $changes));
}

/** @return list<array{code: string, kind: string, label: string, active: bool}> */
function rcsList(StaffUser $by, bool $activeOnly = false): array
{
    return rcsAsStaff(fn (): array => app(RootCauseList::class)->list($by, $activeOnly));
}

function rcsTag(StaffUser $by, string $caseId, string $code): string
{
    return rcsAsStaff(fn (): string => app(TagRootCause::class)->handle($by, $caseId, $code, '192.0.2.72'));
}

/** @return list<array<string, mixed>> */
function rcsHistory(StaffUser $by, string $caseId): array
{
    return rcsAsStaff(fn (): array => app(TagRootCause::class)->history($by, $caseId));
}

function rcsThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** @return list<object> the audit events about $subject, oldest first */
function rcsEvents(string $subject): array
{
    return DB::select('SELECT actor_kind, actor_ref, actor_role, action, case_id, data, host(source_ip) AS ip FROM audit.events WHERE subject = ? ORDER BY id', [$subject]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rcs');
    $this->approver = $this->staff('Approver Rcs');
    $this->owner = rcsStaff('Content Owner Rcs', 'content_owner', null);
    $this->officer = rcsStaff('Officer Rcs', 'case_officer');
    $this->supervisor = rcsStaff('Supervisor Rcs', 'supervisor');
    rcsAdd($this->owner, 'late_service', 'service', 'Synthetic: the service came late');
    rcsAdd($this->owner, 'unclear_rule', 'regulation', 'Synthetic: the rule is unclear');
    $this->case = rcsCase('HR-2026-RCS01');
});

it('lets a content owner add root causes, on the audit chain, and staff read the list', function () {
    rcsAdd($this->owner, 'rude_staff', 'conduct', '  Synthetic: staff were rude  ');
    rcsAdd($this->owner, 'old_law', 'law', 'Synthetic: the law is out of date');
    rcsAdd($this->owner, 'b_other', 'other', 'Synthetic: something else');
    rcsAdd($this->owner, 'a_service', 'service', 'Synthetic: unclear service hours');

    expect(rcsList($this->officer))->toBe([
        ['code' => 'old_law', 'kind' => 'law', 'label' => 'Synthetic: the law is out of date', 'active' => true],
        ['code' => 'unclear_rule', 'kind' => 'regulation', 'label' => 'Synthetic: the rule is unclear', 'active' => true],
        ['code' => 'late_service', 'kind' => 'service', 'label' => 'Synthetic: the service came late', 'active' => true],
        ['code' => 'a_service', 'kind' => 'service', 'label' => 'Synthetic: unclear service hours', 'active' => true],
        ['code' => 'rude_staff', 'kind' => 'conduct', 'label' => 'Synthetic: staff were rude', 'active' => true],
        ['code' => 'b_other', 'kind' => 'other', 'label' => 'Synthetic: something else', 'active' => true],
    ]);

    $events = rcsEvents('config.root_causes:rude_staff');
    expect($events)->toHaveCount(1)
        ->and($events[0]->actor_kind)->toBe('staff')
        ->and($events[0]->actor_ref)->toBe($this->owner->id)
        ->and($events[0]->actor_role)->toBe('content_owner')
        ->and($events[0]->action)->toBe('config.root_cause_created')
        ->and($events[0]->case_id)->toBeNull()
        ->and(json_decode($events[0]->data, true))->toBe(['changes' => [
            'code' => 'rude_staff', 'kind' => 'conduct', 'label' => 'Synthetic: staff were rude', 'active' => true,
        ]]);
});

it('lets a content owner change the kind and label and retire an entry, keeping its code', function () {
    rcsChange($this->owner, 'late_service', ['kind' => 'conduct', 'label' => ' Synthetic: staff came late ']);
    rcsChange($this->owner, 'unclear_rule', ['active' => false]);
    // no real change: no audit event
    rcsChange($this->owner, 'late_service', ['kind' => 'conduct']);

    expect(rcsList($this->officer))->toBe([
        ['code' => 'late_service', 'kind' => 'conduct', 'label' => 'Synthetic: staff came late', 'active' => true],
        ['code' => 'unclear_rule', 'kind' => 'regulation', 'label' => 'Synthetic: the rule is unclear', 'active' => false],
    ])->and(rcsList($this->officer, true))->toBe([
        ['code' => 'late_service', 'kind' => 'conduct', 'label' => 'Synthetic: staff came late', 'active' => true],
    ]);

    $events = rcsEvents('config.root_causes:late_service');
    expect(array_column($events, 'action'))->toBe(['config.root_cause_created', 'config.root_cause_updated'])
        ->and(json_decode($events[1]->data, true))->toBe(['changes' => [
            'kind' => ['service', 'conduct'],
            'label' => ['Synthetic: the service came late', 'Synthetic: staff came late'],
        ]])
        ->and(json_decode(rcsEvents('config.root_causes:unclear_rule')[1]->data, true))->toBe(['changes' => ['active' => [true, false]]]);

    // brought back
    rcsChange($this->owner, 'unclear_rule', ['active' => true]);
    expect(rcsList($this->officer, true))->toHaveCount(2);
});

it('lets only a content owner in force add or change root causes', function () {
    $ended = rcsStaff('Ended Owner Rcs', 'content_owner', null);
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$ended->id]);
    $disabled = rcsStaff('Disabled Owner Rcs', 'content_owner', null);
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled->id]);

    foreach ([$this->officer, $this->supervisor, $ended, $disabled] as $who) {
        $add = rcsThrown(fn () => rcsAdd($who, 'not_allowed'));
        $change = rcsThrown(fn () => rcsChange($who, 'late_service', ['label' => 'Synthetic: not allowed']));
        expect($add)->toBeInstanceOf(RootCauseChangeRefused::class)
            ->and($add?->getMessage())->toBe('Only a content owner adds or changes root causes.')
            ->and($change)->toBeInstanceOf(RootCauseChangeRefused::class)
            ->and($change?->getMessage())->toBe('Only a content owner adds or changes root causes.');
    }

    expect(DB::scalar("SELECT count(*) FROM config.root_causes WHERE code = 'not_allowed'"))->toBe(0)
        ->and(DB::scalar("SELECT label FROM config.root_causes WHERE code = 'late_service'"))->toBe('Synthetic: the service came late');
});

it('refuses a taken code, an unknown code and unknown fields', function () {
    $taken = rcsThrown(fn () => rcsAdd($this->owner, 'late_service'));
    $missing = rcsThrown(fn () => rcsChange($this->owner, 'no_such_code', ['active' => false]));

    expect($taken)->toBeInstanceOf(RootCauseCodeTaken::class)
        ->and($taken?->getMessage())->toBe('Another root cause already has this code.')
        ->and($missing)->toBeInstanceOf(RootCauseNotFound::class)
        ->and($missing?->getMessage())->toBe('No root cause has that code.')
        ->and(fn () => rcsChange($this->owner, 'late_service', []))->toThrow(InvalidArgumentException::class, 'Change one or more of: kind, label, active.')
        ->and(fn () => rcsChange($this->owner, 'late_service', ['code' => 'renamed']))->toThrow(InvalidArgumentException::class, 'Change one or more of: kind, label, active.')
        ->and(fn () => rcsChange($this->owner, 'late_service', ['label' => 'Synthetic: x', 'code' => 'renamed']))->toThrow(InvalidArgumentException::class);
});

it('refuses a bad entry', function (string $code, string $kind, string $label) {
    $e = rcsThrown(fn () => rcsAdd($this->owner, $code, $kind, $label));

    expect($e)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($e?->getMessage())->toBe('A root cause needs a code of lowercase letters, digits and underscores starting with a letter, '
            .'one of the kinds law, regulation, service, conduct, other, and a label of 3 to 200 characters.')
        ->and($e?->getPrevious())->toBeInstanceOf(QueryException::class);
})->with([
    'a code with a capital' => ['Late', 'service', 'Synthetic: late'],
    'a code starting with a digit' => ['1late', 'service', 'Synthetic: late'],
    'a code with a dash' => ['late-service', 'service', 'Synthetic: late'],
    'an empty code' => ['', 'service', 'Synthetic: late'],
    'a code of 65 characters' => ['a'.str_repeat('b', 64), 'service', 'Synthetic: late'],
    'an unknown kind' => ['late', 'weather', 'Synthetic: late'],
    'a short label' => ['late', 'service', 'ab'],
    'a blank label' => ['late', 'service', '     '],
    'a long label' => ['late', 'service', str_repeat('x', 201)],
]);

it('takes the longest code and the shortest and longest labels', function () {
    rcsAdd($this->owner, 'a'.str_repeat('b', 63), 'other', 'abc');
    rcsAdd($this->owner, 'x', 'other', str_repeat('y', 200));

    expect(DB::scalar('SELECT count(*) FROM config.root_causes'))->toBe(4);
});

it('leaves the touched time out of the changes it records', function () {
    DB::insert("INSERT INTO config.root_causes (code, kind, label, created_at, updated_at) VALUES ('old_cause', 'other', 'Synthetic: an old cause', now() - interval '1 day', now() - interval '1 day')");
    rcsChange($this->owner, 'old_cause', ['label' => 'Synthetic: an older cause']);

    expect(json_decode(rcsEvents('config.root_causes:old_cause')[1]->data, true))->toBe(['changes' => [
        'label' => ['Synthetic: an old cause', 'Synthetic: an older cause'],
    ]]);
});

it('refuses an untrimmed label at the table too', function () {
    $e = rcsThrown(fn () => DB::transaction(fn () => DB::insert("INSERT INTO config.root_causes (code, kind, label) VALUES ('padded', 'other', ' Synthetic: padded ')")));

    expect($e?->getCode())->toBe('23514');
});

it('refuses a change that would break an entry', function () {
    expect(fn () => rcsChange($this->owner, 'late_service', ['kind' => 'weather']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => rcsChange($this->owner, 'late_service', ['label' => 'ab']))->toThrow(InvalidArgumentException::class);
});

it('never changes a code and never deletes an entry', function () {
    $rename = rcsThrown(fn () => rcsAsStaff(function () {
        DB::select("SELECT set_config('app.staff_id', ?, false)", [$this->owner->id]);

        return DB::transaction(fn () => DB::update("UPDATE config.root_causes SET code = 'renamed' WHERE code = 'late_service'"));
    }));
    $delete = rcsThrown(fn () => DB::transaction(fn () => DB::delete("DELETE FROM config.root_causes WHERE code = 'late_service'")));
    $truncate = rcsThrown(fn () => DB::transaction(fn () => DB::statement('TRUNCATE config.root_causes CASCADE')));

    expect($rename)->toBeInstanceOf(QueryException::class)
        ->and($rename?->getCode())->toBe('42501')
        ->and($delete)->toBeInstanceOf(QueryException::class)
        ->and($delete?->getMessage())->toContain('append-only')
        ->and($truncate)->toBeInstanceOf(QueryException::class)
        ->and($truncate?->getMessage())->toContain('append-only')
        ->and(DB::scalar('SELECT count(*) FROM config.root_causes'))->toBe(2);
});

it('lets an officer tag a case, on the audit chain, and shows the history', function () {
    $id = rcsTag($this->officer, $this->case, 'late_service');

    $row = DB::selectOne('SELECT * FROM cases.root_cause_tags WHERE id = ?', [$id]);
    expect($row->case_id)->toBe($this->case)
        ->and($row->code)->toBe('late_service')
        ->and($row->tagged_by)->toBe($this->officer->id)
        ->and($row->tagged_role)->toBe('case_officer');

    $events = rcsEvents('cases.root_cause_tags:'.$id);
    expect($events)->toHaveCount(1)
        ->and($events[0]->actor_kind)->toBe('staff')
        ->and($events[0]->actor_ref)->toBe($this->officer->id)
        ->and($events[0]->actor_role)->toBe('case_officer')
        ->and($events[0]->action)->toBe('case.root_cause_tagged')
        ->and($events[0]->case_id)->toBe($this->case)
        ->and($events[0]->ip)->toBe('192.0.2.72')
        ->and(json_decode($events[0]->data, true))->toBe(['code' => 'late_service', 'previous' => null]);

    $history = rcsHistory($this->supervisor, $this->case);
    expect($history)->toHaveCount(1)
        ->and($history[0])->toMatchArray([
            'id' => $id, 'code' => 'late_service', 'kind' => 'service', 'label' => 'Synthetic: the service came late',
            'tagged_by' => $this->officer->id, 'tagged_role' => 'case_officer', 'current' => true,
        ])
        ->and($history[0]['tagged_at'])->toBeString();
});

it('replaces the root cause with a new tag and keeps the old one as history', function () {
    $first = rcsTag($this->officer, $this->case, 'late_service');
    $second = rcsTag($this->supervisor, $this->case, 'unclear_rule');
    $third = rcsTag($this->officer, $this->case, 'late_service');

    expect(array_map(fn (array $t): array => [$t['id'], $t['code'], $t['tagged_role'], $t['current']], rcsHistory($this->officer, $this->case)))->toBe([
        [$third, 'late_service', 'case_officer', true],
        [$second, 'unclear_rule', 'supervisor', false],
        [$first, 'late_service', 'case_officer', false],
    ])
        ->and(json_decode(rcsEvents('cases.root_cause_tags:'.$second)[0]->data, true))->toBe(['code' => 'unclear_rule', 'previous' => 'late_service'])
        ->and(json_decode(rcsEvents('cases.root_cause_tags:'.$third)[0]->data, true))->toBe(['code' => 'late_service', 'previous' => 'unclear_rule']);
});

it('refuses the root cause the case already has', function () {
    rcsTag($this->officer, $this->case, 'late_service');
    $e = rcsThrown(fn () => rcsTag($this->supervisor, $this->case, 'late_service'));

    expect($e)->toBeInstanceOf(RootCauseTagRefused::class)
        ->and($e?->getMessage())->toBe('The case already has this root cause.')
        ->and(DB::scalar('SELECT count(*) FROM cases.root_cause_tags'))->toBe(1);
});

it('tags a case only once it has left triage', function (string $state, bool $allowed) {
    $case = rcsCase('HR-2026-RCS02', $state);
    $e = rcsThrown(fn () => rcsTag($this->officer, $case, 'late_service'));

    if ($allowed) {
        expect($e)->toBeNull();
    } else {
        expect($e)->toBeInstanceOf(RootCauseTagRefused::class)
            ->and($e?->getMessage())->toBe('A case is tagged once it has left triage.');
    }
})->with([
    'registered' => ['registered', false],
    'triage' => ['triage', false],
    'assigned' => ['assigned', true],
    'awaiting the citizen' => ['awaiting_citizen', true],
    'on hold' => ['on_hold', true],
    'pending approval' => ['pending_approval', true],
    'resolved' => ['resolved', true],
    'appeal' => ['appeal', true],
    'closed' => ['closed', true],
]);

it('tags only with an active code from the list', function () {
    rcsChange($this->owner, 'unclear_rule', ['active' => false]);

    foreach (['unclear_rule', 'no_such_code', ''] as $code) {
        $e = rcsThrown(fn () => rcsTag($this->officer, $this->case, $code));
        expect($e)->toBeInstanceOf(InvalidArgumentException::class)
            ->and($e?->getMessage())->toBe('Choose an active root cause from the list.');
    }
    expect(DB::scalar('SELECT count(*) FROM cases.root_cause_tags'))->toBe(0);
});

it('keeps a retired root cause in the history of the cases it tags', function () {
    rcsTag($this->officer, $this->case, 'unclear_rule');
    rcsChange($this->owner, 'unclear_rule', ['active' => false]);

    expect(rcsHistory($this->officer, $this->case)[0])->toMatchArray(['code' => 'unclear_rule', 'label' => 'Synthetic: the rule is unclear', 'current' => true]);
});

it('lets each case-handling role tag, and no other', function () {
    $head = rcsStaff('Office Head Rcs', 'office_head');
    $handler = rcsStaff('Handler Rcs', 'independent_queue_handler', null, true);
    $senior = rcsCase('HR-2026-RCS03', 'investigation', RCS_OFFICE, 'senior_official');

    rcsTag($head, $this->case, 'late_service');
    rcsTag($handler, $senior, 'late_service');
    expect(DB::select('SELECT tagged_role FROM cases.root_cause_tags ORDER BY tagged_at'))->toEqual([
        (object) ['tagged_role' => 'office_head'], (object) ['tagged_role' => 'independent_queue_handler'],
    ]);

    $triage = rcsStaff('Triage Rcs', 'triage_officer');
    $auditor = rcsStaff('Auditor Rcs', 'auditor', null);
    $ended = rcsStaff('Ended Officer Rcs', 'case_officer');
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$ended->id]);
    $disabled = rcsStaff('Disabled Officer Rcs', 'case_officer');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled->id]);

    foreach ([$this->owner, $triage, $auditor, $ended, $disabled] as $who) {
        $e = rcsThrown(fn () => rcsTag($who, $this->case, 'unclear_rule'));
        expect($e)->toBeInstanceOf(QueueNotAllowed::class)
            ->and($e?->getMessage())->toBe('Root causes are tagged by case-handling staff.');
    }
    expect(DB::scalar('SELECT count(*) FROM cases.root_cause_tags'))->toBe(2);
});

it('records the officer role first when a person holds several', function () {
    $both = rcsStaff('Officer Supervisor Rcs', 'supervisor');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?)",
        [$both->id, RCS_OFFICE, $this->granter, $this->approver],
    );
    rcsTag($both, $this->case, 'late_service');

    expect(DB::scalar('SELECT tagged_role FROM cases.root_cause_tags'))->toBe('case_officer');
});

it('does not tell a case it cannot see from one that does not exist', function () {
    $elsewhere = rcsCase('HR-2026-RCS04', 'investigation', RCS_OTHER_OFFICE);
    $senior = rcsCase('HR-2026-RCS05', 'investigation', RCS_OFFICE, 'senior_official');
    $excluded = rcsCase('HR-2026-RCS06');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$excluded, $this->officer->id]);
    $gone = rcsCase('HR-2026-RCS07', 'closed');
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$gone]);

    foreach ([$elsewhere, $senior, $excluded, $gone, '00000000-0000-7000-8000-00000000dead', 'not-a-uuid'] as $case) {
        $e = rcsThrown(fn () => rcsTag($this->officer, $case, 'late_service'));
        expect($e)->toBeInstanceOf(CaseNotFound::class)
            ->and($e?->getMessage())->toBe('No such case.');
    }
    expect(DB::scalar('SELECT count(*) FROM cases.root_cause_tags'))->toBe(0);
});

it('shows a case\'s tags only to staff who see the case', function () {
    $elsewhere = rcsStaff('Elsewhere Rcs', 'supervisor', RCS_OTHER_OFFICE);
    $excluded = rcsStaff('Excluded Rcs', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);
    rcsTag($this->officer, $this->case, 'late_service');

    expect(rcsHistory($this->supervisor, $this->case))->toHaveCount(1)
        ->and(rcsHistory($elsewhere, $this->case))->toBe([])
        ->and(rcsHistory($excluded, $this->case))->toBe([])
        ->and(rcsHistory($this->supervisor, 'not-a-uuid'))->toBe([])
        ->and(rcsHistory($this->supervisor, '00000000-0000-7000-8000-00000000dead'))->toBe([]);
});

it('keeps tags append-only, even for staff', function () {
    $id = rcsTag($this->officer, $this->case, 'late_service');

    $insert = rcsThrown(fn () => rcsAsStaff(fn () => DB::transaction(fn () => DB::insert(
        "INSERT INTO cases.root_cause_tags (case_id, code, tagged_by, tagged_role) VALUES (?, 'unclear_rule', ?, 'case_officer')",
        [$this->case, $this->officer->id],
    ))));
    $update = rcsThrown(fn () => DB::transaction(fn () => DB::update("UPDATE cases.root_cause_tags SET code = 'unclear_rule' WHERE id = ?", [$id])));
    $delete = rcsThrown(fn () => DB::transaction(fn () => DB::delete('DELETE FROM cases.root_cause_tags WHERE id = ?', [$id])));
    $truncate = rcsThrown(fn () => DB::transaction(fn () => DB::statement('TRUNCATE cases.root_cause_tags')));

    expect($insert?->getCode())->toBe('42501')
        ->and($update?->getMessage())->toContain('append-only')
        ->and($delete?->getMessage())->toContain('append-only')
        ->and($truncate?->getMessage())->toContain('append-only')
        ->and(DB::scalar('SELECT code FROM cases.root_cause_tags WHERE id = ?', [$id]))->toBe('late_service');
});

it('keeps tags when the case is tombstoned, so reports can count them', function () {
    rcsTag($this->officer, $this->case, 'late_service');
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->case]);

    expect(DB::scalar('SELECT count(*) FROM cases.root_cause_tags WHERE case_id = ?', [$this->case]))->toBe(1)
        ->and(fn () => rcsTag($this->officer, $this->case, 'unclear_rule'))->toThrow(CaseNotFound::class);
});

it('grants the tagging function to staff only', function () {
    expect(DB::scalar("SELECT has_function_privilege('gms_staff', 'cases.tag_root_cause(uuid, text, inet)', 'EXECUTE')"))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('gms_citizen', 'cases.tag_root_cause(uuid, text, inet)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('gms_worker', 'cases.tag_root_cause(uuid, text, inet)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_table_privilege('gms_citizen', 'config.root_causes', 'SELECT')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_table_privilege('gms_citizen', 'cases.root_cause_tags', 'SELECT')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_table_privilege('gms_staff', 'config.root_causes', 'DELETE')"))->toBeFalse();
});
