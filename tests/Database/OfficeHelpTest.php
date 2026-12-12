<?php

use App\Actions\Cases\OfficeHelp;
use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Help from another office (FM-042; issue #344; Q132). Synthetic staff,
| offices and cases only.
*/

const HLP_QUESTION = 'Does your office hold the 2025 land register for kebele 04?';

/** A member of staff with $role, scoped to the lead office ('office'), the helping office ('helper'), a third office ('third'), or the region. */
function hlpStaff(string $name, string $role, string $scope = 'office'): StaffUser
{
    $id = test()->staff($name);
    $office = match ($scope) {
        'office' => test()->office,
        'helper' => test()->helperOffice,
        'third' => test()->thirdOffice,
        default => null,
    };
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? $scope : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function hlp(): OfficeHelp
{
    return app(OfficeHelp::class);
}

/** Moves the case to $state, as the state machine would. */
function hlpMove(string $case, string $state): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = now(), closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $state === 'closed' ? 'resolved' : null, $state === 'closed' ? now() : null, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** The Addis Ababa day $days from today, Y-m-d. */
function hlpDay(int $days = 0): string
{
    return (string) DB::scalar("SELECT ((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::integer)::text", [$days]);
}

/** @param  array<string, mixed>  $args */
function hlpAsk(StaffUser $user, array $args = []): string
{
    $args += ['case' => test()->case, 'office' => test()->helperOffice, 'question' => HLP_QUESTION, 'due' => hlpDay(5)];

    return hlp()->ask($user, $args['case'], $args['office'], $args['question'], $args['due'], '192.0.2.150');
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function hlpState(string $sql, array $bindings = []): string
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

/** The exception's message from $callback, as "Class: message"; '' when it passes. */
function hlpThrown(Closure $callback): string
{
    try {
        $callback();
    } catch (Throwable $e) {
        return class_basename($e).': '.$e->getMessage();
    }

    return '';
}

/** @return list<array<string, mixed>> */
function hlpInbox(StaffUser $user): array
{
    return test()->asRole('gms_staff', $user->id, fn (): array => hlp()->inbox($user));
}

/** @return list<array<string, mixed>> */
function hlpForCase(StaffUser $user, ?string $case = null): array
{
    return test()->asRole('gms_staff', $user->id, fn (): array => hlp()->forCase($user, $case ?? test()->case));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Hlp');
    $this->approver = $this->staff('Approver Hlp');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HLP-A', 'Synthetic lead office') RETURNING id");
    $this->helperOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HLP-B', 'Synthetic helping office') RETURNING id");
    $this->thirdOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HLP-C', 'Synthetic third office') RETURNING id");
    $this->officer = hlpStaff('Officer Hlp', 'case_officer');
    $this->colleague = hlpStaff('Colleague Hlp', 'case_officer');
    $this->supervisor = hlpStaff('Supervisor Hlp', 'supervisor');
    $this->helper = hlpStaff('Helper Hlp', 'case_officer', 'helper');
    $this->helperHead = hlpStaff('Helper Head Hlp', 'office_head', 'helper');
    $this->thirdHead = hlpStaff('Third Head Hlp', 'office_head', 'third');
    $this->case = $this->case('HR-2026-HLP01', $this->office);
    hlpMove($this->case, 'investigation');
});

it('reaches the table only through the functions and the case-visible policy', function () {
    $can = fn (string $role, string $function): bool => (bool) DB::scalar("SELECT has_function_privilege(?, ?, 'EXECUTE')", [$role, $function]);
    $staff = ['cases.ask_office_help(uuid, uuid, text, date, inet)', 'cases.answer_help_request(uuid, text, inet)',
        'cases.decline_help_request(uuid, text, inet)', 'cases.withdraw_help_request(uuid, text, inet)', 'cases.help_inbox()'];

    foreach (['gms_staff', 'gms_worker', 'gms_citizen', 'gms_report', 'gms_audit', 'public'] as $role) {
        foreach ($staff as $function) {
            expect($can($role, $function))->toBe($role === 'gms_staff', "{$role} {$function}");
        }
        foreach (['cases.open_help_request_for_update(uuid, text)', 'cases.helps_with(cases.help_requests, text[])',
            'cases.help_requests_tombstoned()', 'cases.guard_help_request()'] as $function) {
            expect($can($role, $function))->toBeFalse("{$role} {$function}");
        }
    }

    hlpAsk($this->officer);
    $id = DB::scalar('SELECT id FROM cases.help_requests');
    expect(DB::selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = 'cases.help_requests'::regclass"))
        ->toEqual((object) ['relrowsecurity' => true, 'relforcerowsecurity' => true])
        ->and(test()->asRole('gms_staff', $this->officer->id, fn () => DB::scalar('SELECT count(*) FROM cases.help_requests')))->toBe(1)
        // The office asked does not see the case, so it does not read the row either.
        ->and(test()->asRole('gms_staff', $this->helper->id, fn () => DB::scalar('SELECT count(*) FROM cases.help_requests')))->toBe(0)
        ->and(test()->asRole('gms_staff', $this->officer->id, fn () => hlpState("UPDATE cases.help_requests SET status = 'answered' WHERE id = ?", [$id])))->toBe('42501')
        ->and(test()->asRole('gms_staff', $this->officer->id, fn () => hlpState('DELETE FROM cases.help_requests WHERE id = ?', [$id])))->toBe('42501')
        ->and(test()->asRole('gms_staff', $this->officer->id, fn () => hlpState(
            'INSERT INTO cases.help_requests (case_id, from_office_id, to_office_id, question, due_on, asked_by, asked_role) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$this->case, $this->office, $this->thirdOffice, HLP_QUESTION, hlpDay(), $this->officer->id, 'case_officer'],
        )))->toBe('42501');
});

it('asks another office, which answers, with each step on the audit chain', function () {
    $id = hlpAsk($this->officer);

    expect(DB::selectOne('SELECT case_id, from_office_id, to_office_id, question, due_on::text AS due_on, status, reply, asked_by, asked_role, closed_by FROM cases.help_requests WHERE id = ?', [$id]))
        ->toEqual((object) ['case_id' => $this->case, 'from_office_id' => $this->office, 'to_office_id' => $this->helperOffice,
            'question' => HLP_QUESTION, 'due_on' => hlpDay(5), 'status' => 'open', 'reply' => null,
            'asked_by' => $this->officer->id, 'asked_role' => 'case_officer', 'closed_by' => null]);

    $inbox = hlpInbox($this->helper);
    expect($inbox)->toHaveCount(1)
        ->and($inbox[0])->toMatchArray(['id' => $id, 'from_office_id' => $this->office, 'from_office_name' => 'Synthetic lead office',
            'to_office_id' => $this->helperOffice, 'to_office_name' => 'Synthetic helping office', 'question' => HLP_QUESTION,
            'due_on' => hlpDay(5), 'overdue' => false, 'status' => 'open', 'reply' => null, 'closed_at' => null])
        ->and(array_keys($inbox[0]))->toBe(['id', 'from_office_id', 'from_office_name', 'to_office_id', 'to_office_name', 'question', 'due_on', 'overdue', 'asked_at', 'status', 'reply', 'closed_at'])
        ->and(hlpInbox($this->thirdHead))->toBe([])
        ->and(hlpInbox($this->officer))->toBe([]);

    hlp()->answer($this->helper, $id, "  Yes: the register is in our archive, shelf 12.\n", '192.0.2.151');
    $row = DB::selectOne('SELECT status, reply, closed_by, closed_role, closed_at IS NOT NULL AS closed FROM cases.help_requests WHERE id = ?', [$id]);
    expect($row)->toEqual((object) ['status' => 'answered', 'reply' => 'Yes: the register is in our archive, shelf 12.',
        'closed_by' => $this->helper->id, 'closed_role' => 'case_officer', 'closed' => true])
        ->and(hlpForCase($this->supervisor)[0])->toMatchArray(['id' => $id, 'status' => 'answered', 'reply' => 'Yes: the register is in our archive, shelf 12.',
            'to_office_name' => 'Synthetic helping office', 'closed_by' => $this->helper->id]);

    $events = array_map(
        fn (object $e): array => [$e->action, $e->actor_ref, $e->actor_role, $e->case_id, $e->subject, json_decode($e->data, true), $e->ip],
        DB::select("SELECT action, actor_ref, actor_role, case_id, subject, data, host(source_ip) AS ip FROM audit.events WHERE action LIKE 'help.%' ORDER BY id"),
    );
    expect($events)->toBe([
        ['help.asked', $this->officer->id, 'case_officer', $this->case, 'cases.help_requests:'.$id, ['due_on' => hlpDay(5), 'office' => $this->helperOffice], '192.0.2.150'],
        ['help.answered', $this->helper->id, 'case_officer', $this->case, 'cases.help_requests:'.$id, ['office' => $this->helperOffice], '192.0.2.151'],
    ]);
});

it('asks only on a case being worked on, of another active office, once at a time', function () {
    foreach (['registered', 'triage', 'resolved', 'closed'] as $state) {
        hlpMove($this->case, $state);
        expect(hlpThrown(fn () => hlpAsk($this->officer)))->toBe('HelpRequestRefused: Help is asked while the case is being worked on.', $state);
    }
    foreach (['assigned', 'investigation', 'awaiting_citizen', 'on_hold', 'pending_approval', 'appeal'] as $state) {
        hlpMove($this->case, $state);
        $id = hlpAsk($this->officer);
        hlp()->withdraw($this->officer, $id, 'Asked in error.');
    }

    hlpAsk($this->officer);
    expect(hlpThrown(fn () => hlpAsk($this->colleague)))->toBe('HelpRequestRefused: That office already has an open request on this case.')
        ->and(hlpAsk($this->colleague, ['office' => $this->thirdOffice]))->toBeString()
        ->and(hlpThrown(fn () => hlpAsk($this->officer, ['office' => $this->office])))->toBe('InvalidArgumentException: Help is asked of another active office.')
        ->and(hlpThrown(fn () => hlpAsk($this->officer, ['office' => 'not-a-uuid'])))->toBe('InvalidArgumentException: Help is asked of another active office.')
        ->and(hlpThrown(fn () => hlpAsk($this->officer, ['office' => '00000000-0000-7000-8000-000000000000'])))->toBe('InvalidArgumentException: Help is asked of another active office.');

    $closed = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-HLP-D', 'Closed office', false) RETURNING id");
    expect(hlpThrown(fn () => hlpAsk($this->officer, ['office' => $closed])))->toBe('InvalidArgumentException: Help is asked of another active office.');

    // Not for a senior-official case, even by the independent queue that sees it.
    $senior = $this->case('HR-2026-HLP02', $this->office, 'senior_official');
    hlpMove($senior, 'investigation');
    $queue = hlpStaff('Queue Hlp', 'independent_queue_handler', 'independent_queue');
    expect(hlpThrown(fn () => hlpAsk($queue, ['case' => $senior])))->toBe('HelpRequestRefused: A senior-official case stays with the independent queue.')
        ->and(hlpThrown(fn () => hlpAsk($this->officer, ['case' => $senior])))->toBe('CaseNotFound: No such case.');

    hlpMove($this->case, 'closed');
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->case]);
    expect(hlpThrown(fn () => hlpAsk($this->officer, ['office' => $closed])))->toBe('CaseNotFound: No such case.');
});

it('lets only the staff who handle cases and see the case ask', function () {
    $elsewhere = hlpStaff('Elsewhere Hlp', 'case_officer', 'third');
    $translator = hlpStaff('Translator Hlp', 'translator', 'region');
    $regional = hlpStaff('Regional Hlp', 'supervisor', 'region');

    expect(hlpThrown(fn () => hlpAsk($elsewhere)))->toBe('CaseNotFound: No such case.')
        ->and(hlpThrown(fn () => hlpAsk($this->helper)))->toBe('CaseNotFound: No such case.')
        ->and(hlpThrown(fn () => hlpAsk($translator)))->toBe('HelpRequestRefused: Only the staff who handle cases ask another office for help.')
        ->and(hlpThrown(fn () => hlpAsk($this->officer, ['case' => 'not-a-uuid'])))->toBe('CaseNotFound: No such case.')
        ->and(hlpAsk($regional))->toBeString();

    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->colleague->id]);
    expect(hlpThrown(fn () => hlpAsk($this->colleague, ['office' => $this->thirdOffice])))->toBe('CaseNotFound: No such case.');
});

it('says in plain words what was wrong with a request', function (array $args, string $message) {
    $args = array_map(fn (mixed $v): mixed => is_string($v) ? str_replace('{yesterday}', hlpDay(-1), $v) : $v, $args);

    expect(hlpThrown(fn () => hlpAsk($this->officer, $args)))->toBe("InvalidArgumentException: {$message}");
})->with([
    'short question' => [['question' => " \n Too short \t"], 'A question has 10 to 2000 characters.'],
    'long question' => [['question' => str_repeat('ሀ', 2001)], 'A question has 10 to 2000 characters.'],
    'due yesterday' => [['due' => '{yesterday}'], 'An answer is due today or later, on a valid date.'],
    'no such day' => [['due' => '2026-02-30'], 'An answer is due today or later, on a valid date.'],
    'not a day' => [['due' => 'soon'], 'An answer is due today or later, on a valid date.'],
]);

it('takes the shortest and longest question, due today', function () {
    $short = hlpAsk($this->officer, ['question' => '  Ten chars.  ', 'due' => hlpDay()]);
    $long = hlpAsk($this->officer, ['question' => str_repeat('ሀ', 2000), 'office' => $this->thirdOffice]);

    expect(DB::scalar('SELECT question FROM cases.help_requests WHERE id = ?', [$short]))->toBe('Ten chars.')
        ->and(DB::scalar('SELECT char_length(question) FROM cases.help_requests WHERE id = ?', [$long]))->toBe(2000);
});

it('takes today from Addis Ababa, whatever the session time zone', function () {
    DB::statement("SET LOCAL TIME ZONE 'Etc/GMT+12'");
    $yesterday = (string) DB::scalar("SELECT ((now() AT TIME ZONE 'Africa/Addis_Ababa')::date - 1)::text");
    expect(hlpThrown(fn () => hlpAsk($this->officer, ['due' => $yesterday])))->toBe('InvalidArgumentException: An answer is due today or later, on a valid date.');
    DB::statement("SET LOCAL TIME ZONE 'Etc/GMT-14'");
    $today = (string) DB::scalar("SELECT (now() AT TIME ZONE 'Africa/Addis_Ababa')::date::text");
    expect(hlpAsk($this->officer, ['due' => $today]))->toBeString();
    DB::select("SELECT set_config('TimeZone', 'UTC', true)");
});

it('lets the office asked answer, and only a supervisor or office head there decline', function () {
    $answered = hlpAsk($this->officer);
    $declined = hlpAsk($this->officer, ['office' => $this->thirdOffice]);
    $second = $this->case('HR-2026-HLP03', $this->office);
    hlpMove($second, 'investigation');
    $other = hlpAsk($this->colleague, ['case' => $second]);

    expect(hlpThrown(fn () => hlp()->answer($this->officer, $answered, 'We answer our own question.')))->toBe('HelpRequestNotFound: No help request has that id.')
        ->and(hlpThrown(fn () => hlp()->answer($this->thirdHead, $answered, 'Not ours to answer.')))->toBe('HelpRequestNotFound: No help request has that id.')
        ->and(hlpThrown(fn () => hlp()->answer($this->helper, 'not-a-uuid', 'Yes.')))->toBe('HelpRequestNotFound: No help request has that id.')
        ->and(hlpThrown(fn () => hlp()->answer($this->helper, '00000000-0000-7000-8000-000000000000', 'Yes.')))->toBe('HelpRequestNotFound: No help request has that id.')
        ->and(hlpThrown(fn () => hlp()->answer($this->helper, $answered, ' ab ')))->toBe('InvalidArgumentException: An answer has 3 to 2000 characters.')
        ->and(hlpThrown(fn () => hlp()->answer($this->helper, $answered, str_repeat('ሀ', 2001))))->toBe('InvalidArgumentException: An answer has 3 to 2000 characters.')
        ->and(hlpThrown(fn () => hlp()->decline($this->helper, $answered, 'Not ours.')))->toBe('HelpRequestRefused: A supervisor or office head of the office asked declines a request.')
        ->and(hlpThrown(fn () => hlp()->decline($this->thirdHead, $declined, 'ab')))->toBe('InvalidArgumentException: A declined or withdrawn request gives a reason of 3 to 2000 characters.');

    hlp()->answer($this->helperHead, $answered, 'Yes.');
    hlp()->decline($this->thirdHead, $declined, str_repeat('ሀ', 2000));
    expect(DB::select('SELECT status, closed_by, closed_role FROM cases.help_requests WHERE id IN (?, ?) ORDER BY status', [$answered, $declined]))
        ->toEqual([(object) ['status' => 'answered', 'closed_by' => $this->helperHead->id, 'closed_role' => 'office_head'],
            (object) ['status' => 'declined', 'closed_by' => $this->thirdHead->id, 'closed_role' => 'office_head']])
        ->and(hlpThrown(fn () => hlp()->answer($this->helper, $answered, 'Again.')))->toBe('HelpRequestRefused: The request is already answered, declined or withdrawn.')
        ->and(hlpThrown(fn () => hlp()->decline($this->helperHead, $answered, 'Again.')))->toBe('HelpRequestRefused: The request is already answered, declined or withdrawn.')
        ->and(hlpThrown(fn () => hlp()->withdraw($this->officer, $declined, 'Again.')))->toBe('HelpRequestRefused: The request is already answered, declined or withdrawn.');

    // Someone in the office asked who is excluded from the case cannot act on it, or see it in the inbox.
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$second, $this->helper->id]);
    expect(hlpThrown(fn () => hlp()->answer($this->helper, $other, 'I know this one.')))->toBe('HelpRequestNotFound: No help request has that id.')
        ->and(array_column(hlpInbox($this->helper), 'id'))->toBe([$answered])
        ->and(array_column(hlpInbox($this->helperHead), 'id'))->toBe([$other, $answered]);

    // A staff member who no longer holds the role no longer helps.
    DB::update("UPDATE access.role_assignments SET valid_to = now() - interval '1 second', valid_from = now() - interval '1 day' WHERE staff_user_id = ?", [$this->helperHead->id]);
    expect(hlpThrown(fn () => hlp()->answer($this->helperHead, $other, 'Still here.')))->toBe('HelpRequestNotFound: No help request has that id.')
        ->and(hlpInbox($this->helperHead))->toBe([]);

    // A tombstoned case takes its requests out of reach.
    hlpMove($second, 'closed');
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$second]);
    $staffer = hlpStaff('Helper Two Hlp', 'supervisor', 'helper');
    expect(hlpThrown(fn () => hlp()->decline($staffer, $other, 'Too late.')))->toBe('HelpRequestNotFound: No help request has that id.')
        ->and(array_column(hlpInbox($staffer), 'id'))->toBe([$answered]);
});

it('lets whoever asked, a supervisor or an office head withdraw a request', function () {
    $mine = hlpAsk($this->officer);
    $theirs = hlpAsk($this->officer, ['office' => $this->thirdOffice]);

    expect(hlpThrown(fn () => hlp()->withdraw($this->colleague, $mine, 'Not needed.')))->toBe('HelpRequestRefused: Whoever asked, a supervisor or an office head withdraws a request.')
        ->and(hlpThrown(fn () => hlp()->withdraw($this->helperHead, $mine, 'Not needed.')))->toBe('HelpRequestNotFound: No help request has that id.')
        ->and(hlpThrown(fn () => hlp()->withdraw($this->officer, $mine, 'no')))->toBe('InvalidArgumentException: A declined or withdrawn request gives a reason of 3 to 2000 characters.');

    // Nobody withdraws a request once its case is tombstoned.
    $gone = $this->case('HR-2026-HLP08', $this->office);
    hlpMove($gone, 'investigation');
    $lost = hlpAsk($this->officer, ['case' => $gone]);
    hlpMove($gone, 'closed');
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$gone]);
    expect(hlpThrown(fn () => hlp()->withdraw($this->supervisor, $lost, 'Case is gone.')))->toBe('HelpRequestNotFound: No help request has that id.');

    hlp()->withdraw($this->officer, $mine, 'Found it ourselves.');
    hlp()->withdraw($this->supervisor, $theirs, 'Not needed now.');
    expect(DB::select('SELECT status, reply, closed_by, closed_role FROM cases.help_requests WHERE id IN (?, ?) ORDER BY asked_at', [$mine, $theirs]))->toEqual([
        (object) ['status' => 'withdrawn', 'reply' => 'Found it ourselves.', 'closed_by' => $this->officer->id, 'closed_role' => 'case_officer'],
        (object) ['status' => 'withdrawn', 'reply' => 'Not needed now.', 'closed_by' => $this->supervisor->id, 'closed_role' => 'supervisor'],
    ])
        ->and(DB::select("SELECT action, data->>'office' AS office FROM audit.events WHERE action = 'help.withdrawn' ORDER BY id"))
        ->toEqual([(object) ['action' => 'help.withdrawn', 'office' => $this->helperOffice], (object) ['action' => 'help.withdrawn', 'office' => $this->thirdOffice]])
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'help.declined'"))->toBe(0);

    // The office asked sees a withdrawn request, with its reason, below the open ones.
    $open = hlpAsk($this->colleague);
    expect(array_column(hlpInbox($this->helper), 'status'))->toBe(['open', 'withdrawn'])
        ->and(array_column(hlpInbox($this->helper), 'id'))->toBe([$open, $mine]);
});

it('lists a case requests and an inbox: open first, soonest due, then the latest closed', function () {
    $later = hlpAsk($this->officer, ['due' => hlpDay(9)]);
    $soon = hlpAsk($this->officer, ['office' => $this->thirdOffice, 'due' => hlpDay(1)]);
    $second = $this->case('HR-2026-HLP04', $this->office);
    hlpMove($second, 'investigation');
    $first = hlpAsk($this->officer, ['case' => $second, 'due' => hlpDay(2)]);
    $third = $this->case('HR-2026-HLP05', $this->office);
    $fourth = $this->case('HR-2026-HLP06', $this->office);
    hlpMove($third, 'investigation');
    hlpMove($fourth, 'investigation');
    $done = hlpAsk($this->officer, ['case' => $third]);
    hlp()->answer($this->helper, $done, 'Answered first.');
    $doneLater = hlpAsk($this->officer, ['case' => $fourth]);
    hlp()->answer($this->helper, $doneLater, 'Answered second.');
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update('UPDATE cases.help_requests SET due_on = ? WHERE id IN (?, ?)', [hlpDay(-1), $first, $done]);
    DB::statement('SET LOCAL session_replication_role = origin');

    $inbox = hlpInbox($this->helper);
    expect(array_column($inbox, 'id'))->toBe([$first, $later, $doneLater, $done])
        ->and(array_column($inbox, 'overdue'))->toBe([true, false, false, false]);

    $list = hlpForCase($this->officer);
    expect(array_column($list, 'id'))->toBe([$soon, $later])
        ->and(array_keys($list[0]))->toBe(['id', 'to_office_id', 'to_office_name', 'question', 'due_on', 'overdue', 'status', 'reply', 'asked_by', 'asked_at', 'closed_by', 'closed_at'])
        ->and($list[0])->toMatchArray(['to_office_id' => $this->thirdOffice, 'to_office_name' => 'Synthetic third office', 'due_on' => hlpDay(1),
            'overdue' => false, 'status' => 'open', 'question' => HLP_QUESTION, 'reply' => null, 'asked_by' => $this->officer->id, 'closed_by' => null])
        ->and(hlpForCase($this->officer, $second)[0]['overdue'])->toBeTrue()
        ->and(hlpForCase($this->officer, $third)[0]['overdue'])->toBeFalse()
        ->and(fn () => hlpForCase($this->helper))->toThrow(CaseNotFound::class)
        ->and(fn () => hlpForCase($this->officer, 'not-a-uuid'))->toThrow(CaseNotFound::class);
});

it('never deletes a request or changes it, except to close it once and to clear its texts at the tombstone', function () {
    $id = hlpAsk($this->officer);
    $change = fn (string $set, array $bindings = []): string => hlpState("UPDATE cases.help_requests SET {$set} WHERE id = ?", [...$bindings, $id]);

    expect(hlpThrown(fn () => DB::transaction(fn () => DB::delete('DELETE FROM cases.help_requests WHERE id = ?', [$id]))))
        ->toContain('help requests are never deleted')
        ->and(hlpState('DELETE FROM cases.help_requests WHERE id = ?', [$id]))->toBe('55000')
        ->and(hlpState('TRUNCATE cases.help_requests'))->toBe('42501')
        ->and($change('case_id = ?', [$this->case('HR-2026-HLP07', $this->office)]))->toBe('55000')
        ->and($change('from_office_id = ?', [$this->thirdOffice]))->toBe('55000')
        ->and($change('to_office_id = ?', [$this->thirdOffice]))->toBe('55000')
        ->and($change('due_on = due_on + 1'))->toBe('55000')
        ->and($change('asked_by = ?', [$this->colleague->id]))->toBe('55000')
        ->and($change("asked_role = 'supervisor'"))->toBe('55000')
        ->and($change("asked_at = asked_at - interval '1 day'"))->toBe('55000')
        ->and($change("question = 'Another question here.'"))->toBe('55000')
        ->and($change('question = NULL'))->toBe('55000')
        ->and($change("reply = 'A reply.'"))->toBe('55000');

    hlp()->answer($this->helper, $id, 'The answer.');
    expect($change("status = 'open', reply = NULL, closed_by = NULL, closed_role = NULL, closed_at = NULL"))->toBe('55000')
        ->and($change("status = 'declined'"))->toBe('55000')
        ->and($change('closed_by = ?', [$this->helperHead->id]))->toBe('55000')
        ->and($change("closed_role = 'office_head'"))->toBe('55000')
        ->and($change("closed_at = closed_at - interval '1 day'"))->toBe('55000')
        ->and($change("reply = 'Another answer.'"))->toBe('55000')
        ->and($change('reply = NULL'))->toBe('55000');

    hlpMove($this->case, 'closed');
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->case]);
    expect(DB::selectOne('SELECT question, reply, status FROM cases.help_requests WHERE id = ?', [$id]))
        ->toEqual((object) ['question' => null, 'reply' => null, 'status' => 'answered'])
        ->and($change("question = 'Put back a question.'"))->toBe('55000')
        ->and($change("reply = 'Put back.'"))->toBe('55000');
});

it('keeps the table to its rules on a row written without the functions', function () {
    $insert = fn (array $set): string => hlpState(
        'INSERT INTO cases.help_requests (case_id, from_office_id, to_office_id, question, due_on, status, reply, asked_by, asked_role, closed_by, closed_role, closed_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz)',
        array_values(array_replace([
            'case' => test()->case, 'from' => test()->office, 'to' => test()->helperOffice, 'question' => HLP_QUESTION,
            'due' => hlpDay(), 'status' => 'open', 'reply' => null, 'by' => test()->officer->id, 'role' => 'case_officer',
            'closed_by' => null, 'closed_role' => null, 'closed_at' => null,
        ], $set)),
    );
    $closed = ['status' => 'answered', 'reply' => 'Yes.', 'closed_by' => test()->helper->id, 'closed_role' => 'case_officer', 'closed_at' => '2026-12-01 10:00+03'];

    expect($insert([]))->toBe('')
        ->and($insert(['to' => $this->office]))->toBe('23514')
        ->and($insert(['status' => 'pending']))->toBe('23514')
        ->and($insert(['question' => 'Too short']))->toBe('23514')
        ->and($insert(['question' => str_repeat('a', 2001)]))->toBe('23514')
        ->and($insert(['question' => null]))->toBe('')
        ->and($insert(['reply' => 'A reply while open.']))->toBe('23514')
        ->and($insert($closed))->toBe('')
        ->and($insert(array_replace($closed, ['reply' => 'ab'])))->toBe('23514')
        ->and($insert(array_replace($closed, ['reply' => str_repeat('a', 2001)])))->toBe('23514')
        ->and($insert(array_replace($closed, ['closed_by' => null])))->toBe('23514')
        ->and($insert(array_replace($closed, ['closed_role' => null])))->toBe('23514')
        ->and($insert(array_replace($closed, ['closed_at' => null])))->toBe('23514')
        ->and($insert(array_replace($closed, ['status' => 'open'])))->toBe('23514')
        ->and($insert(['closed_by' => test()->helper->id]))->toBe('23514')
        ->and($insert(['status' => 'answered', 'reply' => 'Yes.']))->toBe('23514');

    hlpAsk($this->officer);
    expect($insert([]))->toBe('23505')
        ->and($insert(['to' => $this->thirdOffice]))->toBe('')
        ->and($insert($closed))->toBe('');
});
