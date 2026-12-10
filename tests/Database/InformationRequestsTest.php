<?php

use App\Actions\Intake\RegisterCase;
use App\Domain\Intake\Submission;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Information requests (issue #137; domain-model.md §1.3 T7, T8, M5).
| Synthetic texts only; every test is rolled back.
*/

const IRQ_OFFICE_A = '00000000-0000-7000-8000-0000000005a1';
const IRQ_OFFICE_B = '00000000-0000-7000-8000-0000000005b1';
const IRQ_QUESTION = 'Synthetic: please send the permit number on your letter.';

/** A staff member with $role, who sees every case unless an office is given. */
function irqStaff(string $name, string $role, ?string $office = null): string
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return $id;
}

/** Run as $role (with $staffId for staff) and keep what it did; 'SQLSTATE …' when refused. */
function irqAs(string $role, ?string $staffId, Closure $callback): mixed
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.$role);
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId ?? '']);
        $result = $callback();
        DB::statement('RESET ROLE');
        DB::select("SELECT set_config('app.staff_id', '', true)");
        DB::commit();

        return $result;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'SQLSTATE '.$e->getCode();
    }
}

/** As the owner, in its own savepoint; 'SQLSTATE …' when refused. */
function irqOwner(Closure $callback): mixed
{
    return irqAs('gms_owner', null, $callback);
}

function irqRequest(string $staffId, string $caseId, ?string $question = IRQ_QUESTION, ?string $language = 'en'): mixed
{
    return irqAs('gms_staff', $staffId, fn () => DB::scalar(
        "SELECT messaging.request_information(?::uuid, ?, ?, '192.0.2.10'::inet)",
        [$caseId, $question, $language],
    ));
}

function irqProvide(string $caseId, string $proof, string $answer = 'Synthetic: the permit number is 0000.', string $language = 'om'): mixed
{
    return irqAs('gms_citizen', null, fn () => DB::scalar(
        'SELECT citizen.provide_information(?::uuid, ?, ?, ?)',
        [$caseId, $proof, $answer, $language],
    ));
}

/** @return list<object>|string */
function irqOpen(string $caseId, string $proof): mixed
{
    return irqAs('gms_citizen', null, fn () => DB::select('SELECT * FROM citizen.open_information_request(?::uuid, ?)', [$caseId, $proof]));
}

function irqTransition(string $staffId, string $caseId, string $action, string $role, ?string $closure = null): mixed
{
    return irqAs('gms_staff', $staffId, fn () => DB::scalar(
        'SELECT cases.staff_transition(?::uuid, ?, ?, NULL, ?)',
        [$caseId, $action, $role, $closure],
    ));
}

function irqForce(string $caseId, array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [...array_values($columns), $caseId]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

function irqRow(string $requestId): object
{
    return DB::selectOne('SELECT * FROM messaging.information_requests WHERE id = ?', [$requestId]);
}

/** The open awaiting_citizen pauses of the case's resolution clock. */
function irqOpenPauses(string $caseId): int
{
    return (int) DB::scalar(
        "SELECT count(*) FROM sla.clock_pauses p JOIN sla.case_clocks k ON k.id = p.clock_id
         WHERE k.case_id = ? AND k.kind = 'resolution' AND p.cause = 'awaiting_citizen' AND p.to_at IS NULL",
        [$caseId],
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Irq');
    $this->approver = $this->staff('Approver Irq');
    $this->officer = irqStaff('Officer Irq', 'case_officer');
    $this->supervisor = irqStaff('Supervisor Irq', 'supervisor');

    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a delayed permit.', descriptionLanguage: 'en',
    ), '492107');
    $this->case = $registered->caseId;
    $this->proof = $registered->proof;

    irqForce($this->case, ['state' => 'investigation', 'lead_office_id' => IRQ_OFFICE_A]);
});

it('asks the citizen with a question in the thread, and pauses the clock', function () {
    $request = irqRequest($this->officer, $this->case);

    expect($request)->toBeString()->not->toStartWith('SQLSTATE');

    $row = irqRow($request);
    $question = DB::selectOne('SELECT * FROM messaging.messages WHERE id = ?', [$row->message_id]);

    expect(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->case]))->toBe('awaiting_citizen')
        ->and($row->case_id)->toBe($this->case)
        ->and($row->requested_by)->toBe($this->officer)
        ->and([$row->ended_at, $row->outcome, $row->answer_message_id, $row->reminders_sent])->toBe([null, null, null, 0])
        ->and([$question->author_kind, $question->author_role, $question->author_staff_id, $question->body, $question->language])
        ->toBe(['staff', 'case_officer', $this->officer, IRQ_QUESTION, 'en'])
        ->and(irqOpenPauses($this->case))->toBe(1)
        ->and(DB::scalar(
            "SELECT count(*) FROM audit.events WHERE case_id = ? AND action = 'case.state_changed' AND data->>'transition' = 't7' AND host(source_ip) = '192.0.2.10'",
            [$this->case],
        ))->toBe(1);
});

it('shows the citizen which message asks, only while the request is open', function () {
    $request = irqRequest($this->officer, $this->case);

    $open = irqOpen($this->case, $this->proof);
    expect($open)->toHaveCount(1)
        ->and($open[0]->question_message_id)->toBe(irqRow($request)->message_id)
        ->and(array_keys((array) $open[0]))->toBe(['question_message_id', 'asked_at'])
        ->and(irqOpen($this->case, 'not-a-proof'))->toBe('SQLSTATE P0002');

    irqProvide($this->case, $this->proof);

    expect(irqOpen($this->case, $this->proof))->toBe([]);
});

it('takes the answer as a message, ends the request and resumes the case and its clock', function () {
    $request = irqRequest($this->officer, $this->case);
    $answer = irqProvide($this->case, $this->proof);

    expect($answer)->toBeString()->not->toStartWith('SQLSTATE');

    $row = irqRow($request);
    $message = DB::selectOne('SELECT * FROM messaging.messages WHERE id = ?', [$answer]);

    expect(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->case]))->toBe('investigation')
        ->and($row->outcome)->toBe('answered')
        ->and($row->answer_message_id)->toBe($answer)
        ->and($row->ended_at)->not->toBeNull()
        ->and([$message->author_kind, $message->author_role, $message->language])->toBe(['citizen', null, 'om'])
        ->and(irqOpenPauses($this->case))->toBe(0)
        ->and(DB::scalar(
            "SELECT count(*) FROM audit.events WHERE case_id = ? AND action = 'case.state_changed' AND data->>'transition' = 't8' AND actor_kind = 'citizen' AND source_ip IS NULL",
            [$this->case],
        ))->toBe(1)
        ->and(irqProvide($this->case, $this->proof))->toBe('SQLSTATE 55000');
});

it('refuses T7 without its question', function () {
    expect(irqTransition($this->officer, $this->case, 'request_information', 'case_officer'))->toBe('SQLSTATE 22023')
        ->and(irqRequest($this->officer, $this->case, null))->toBe('SQLSTATE 22023')
        ->and(irqRequest($this->officer, $this->case, " \n\t "))->toBe('SQLSTATE 22023')
        ->and(irqRequest($this->officer, $this->case, IRQ_QUESTION, 'xx'))->toBe('SQLSTATE 22023')
        ->and(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->case]))->toBe('investigation')
        ->and(DB::scalar('SELECT count(*) FROM messaging.messages WHERE case_id = ?', [$this->case]))->toBe(0)
        ->and(DB::scalar('SELECT count(*) FROM messaging.information_requests'))->toBe(0);
});

it('lets the other transitions through cases.staff_transition as before', function () {
    irqRequest($this->officer, $this->case);

    expect(irqTransition($this->officer, $this->case, 'cancel_request', 'case_officer'))->toBe('T8');
});

it('is for a case officer or the queue handler who can see the case', function () {
    $handler = test()->staff('Handler Irq');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'independent_queue_handler', 'independent_queue', ?, ?)",
        [$handler, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$handler]);
    $elsewhere = irqStaff('Officer Elsewhere Irq', 'case_officer', IRQ_OFFICE_B);

    expect(irqRequest($this->supervisor, $this->case))->toBe('SQLSTATE 42501')
        ->and(irqRequest($elsewhere, $this->case))->toBe('SQLSTATE P0002')
        ->and(irqAs('gms_citizen', null, fn () => DB::scalar(
            "SELECT messaging.request_information(?::uuid, 'Synthetic.', 'en', NULL)", [$this->case],
        )))->toBe('SQLSTATE 42501');

    // The queue handler acts only on senior-official cases.
    expect(irqRequest($handler, $this->case))->toBe('SQLSTATE 42501');
    irqForce($this->case, ['sensitivity' => 'senior_official']);
    $request = irqRequest($handler, $this->case);
    expect(irqRow($request)->requested_by)->toBe($handler)
        ->and(DB::scalar('SELECT author_role FROM messaging.messages WHERE id = ?', [irqRow($request)->message_id]))->toBe('independent_queue_handler');
});

it('asks only during investigation, and one request at a time', function () {
    irqForce($this->case, ['state' => 'assigned']);
    expect(irqRequest($this->officer, $this->case))->toBe('SQLSTATE 55000')
        ->and(DB::scalar('SELECT count(*) FROM messaging.messages WHERE case_id = ?', [$this->case]))->toBe(0);

    irqForce($this->case, ['state' => 'investigation']);
    $first = irqRequest($this->officer, $this->case);
    expect($first)->not->toStartWith('SQLSTATE')
        ->and(irqRequest($this->officer, $this->case))->toBe('SQLSTATE 55000');

    // A second open request on one case is refused by the index too.
    $other = irqOwner(fn () => DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', 'Synthetic: another question.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [$this->officer, $this->case],
    ));
    expect(irqOwner(fn () => DB::insert(
        'INSERT INTO messaging.information_requests (case_id, message_id, requested_by) VALUES (?, ?, ?)',
        [$this->case, $other, $this->officer],
    )))->toBe('SQLSTATE 23505');

    // After it ends, a new request may be made.
    irqProvide($this->case, $this->proof);
    expect(irqRequest($this->officer, $this->case))->toBeString()->not->toStartWith('SQLSTATE')
        ->and(DB::scalar('SELECT count(*) FROM messaging.information_requests WHERE case_id = ?', [$this->case]))->toBe(2);
});

it('ends the request as cancelled when staff take the case back', function () {
    $request = irqRequest($this->officer, $this->case);
    irqTransition($this->officer, $this->case, 'cancel_request', 'case_officer');

    $row = irqRow($request);
    expect([$row->outcome, $row->answer_message_id])->toBe(['cancelled', null])
        ->and($row->ended_at)->not->toBeNull()
        ->and(irqOpenPauses($this->case))->toBe(0)
        ->and(irqOpen($this->case, $this->proof))->toBe([])
        ->and(irqProvide($this->case, $this->proof))->toBe('SQLSTATE 55000');
});

it('ends the request as case_closed when the citizen withdraws', function () {
    $request = irqRequest($this->officer, $this->case);
    irqAs('gms_citizen', null, fn () => DB::select('SELECT citizen.withdraw(?::uuid, ?)', [$this->case, $this->proof]));

    expect(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->case]))->toBe('closed')
        ->and(irqRow($request)->outcome)->toBe('case_closed')
        ->and(irqOpen($this->case, $this->proof))->toBe([])
        ->and(irqProvide($this->case, $this->proof))->toBe('SQLSTATE 55000');
});

it('leaves other state changes alone', function () {
    $request = irqRequest($this->officer, $this->case);
    irqForce($this->case, ['transfer_count' => 1]);

    expect(irqRow($request)->ended_at)->toBeNull();
});

it('refuses an answer when no request is open, and an empty answer', function () {
    irqForce($this->case, ['state' => 'awaiting_citizen']);
    expect(irqProvide($this->case, $this->proof))->toBe('SQLSTATE 55000')
        ->and(irqOpen($this->case, $this->proof))->toBe([]);

    irqForce($this->case, ['state' => 'investigation']);
    $request = irqRequest($this->officer, $this->case);

    expect(irqProvide($this->case, $this->proof, " \n "))->toBe('SQLSTATE 23514')
        ->and(irqProvide($this->case, 'not-a-proof'))->toBe('SQLSTATE P0002')
        ->and(irqRow($request)->ended_at)->toBeNull()
        ->and(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->case]))->toBe('awaiting_citizen');

    // An answered request stays answered, even if the case is back in awaiting_citizen.
    irqProvide($this->case, $this->proof);
    irqForce($this->case, ['state' => 'awaiting_citizen']);
    expect(irqOpen($this->case, $this->proof))->toBe([])
        ->and(irqProvide($this->case, $this->proof))->toBe('SQLSTATE 55000');
});

it('takes the answer even after the day\'s message cap', function () {
    $request = irqRequest($this->officer, $this->case);
    for ($i = 0; $i < 20; $i++) {
        expect(irqAs('gms_citizen', null, fn () => DB::scalar(
            "SELECT citizen.post_message(?::uuid, ?, 'Synthetic message.', 'en')", [$this->case, $this->proof],
        )))->not->toStartWith('SQLSTATE');
    }

    expect(irqAs('gms_citizen', null, fn () => DB::scalar(
        "SELECT citizen.post_message(?::uuid, ?, 'Synthetic message.', 'en')", [$this->case, $this->proof],
    )))->toBe('SQLSTATE 53400')
        ->and(irqProvide($this->case, $this->proof))->not->toStartWith('SQLSTATE')
        ->and(irqRow($request)->outcome)->toBe('answered');
});

it('does not take an ordinary message as the answer (Q52)', function () {
    $request = irqRequest($this->officer, $this->case);
    irqAs('gms_citizen', null, fn () => DB::scalar(
        "SELECT citizen.post_message(?::uuid, ?, 'Synthetic: what number do you mean?', 'en')", [$this->case, $this->proof],
    ));

    expect(irqRow($request)->ended_at)->toBeNull()
        ->and(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->case]))->toBe('awaiting_citizen');
});

it('never deletes a request, and changes one only to count reminders and to end it once', function () {
    $request = irqRequest($this->officer, $this->case);
    $update = fn (string $set, array $bindings = []) => irqOwner(fn () => DB::update(
        "UPDATE messaging.information_requests SET {$set} WHERE id = ?", [...$bindings, $request],
    ));

    expect(irqOwner(fn () => DB::delete('DELETE FROM messaging.information_requests WHERE id = ?', [$request])))->toBe('SQLSTATE 55000')
        ->and($update('requested_by = ?', [$this->supervisor]))->toBe('SQLSTATE 55000')
        ->and($update('opened_at = opened_at - interval \'1 day\''))->toBe('SQLSTATE 55000')
        ->and($update('case_id = case_id'))->toBe(1)
        ->and($update('reminders_sent = 1'))->toBe('SQLSTATE 55000')
        ->and($update('last_reminder_at = clock_timestamp()'))->toBe('SQLSTATE 55000')
        ->and($update('reminders_sent = 1, last_reminder_at = clock_timestamp()'))->toBe(1)
        ->and($update('reminders_sent = 2, last_reminder_at = clock_timestamp()'))->toBe(1)
        ->and($update('reminders_sent = 1'))->toBe('SQLSTATE 55000')
        ->and($update("ended_at = clock_timestamp(), outcome = 'answered'"))->toBe('SQLSTATE 23514')
        ->and($update('ended_at = clock_timestamp()'))->toBe('SQLSTATE 23514')
        ->and($update("outcome = 'cancelled'"))->toBe('SQLSTATE 23514')
        ->and($update("ended_at = clock_timestamp(), outcome = 'cancelled'"))->toBe(1)
        ->and($update("outcome = 'case_closed'"))->toBe('SQLSTATE 55000')
        ->and($update('reminders_sent = 3, last_reminder_at = clock_timestamp()'))->toBe('SQLSTATE 55000');

    expect(irqRow($request)->reminders_sent)->toBe(2);

    // A reminder is counted with its time, from the first insert.
    $other = irqOwner(fn () => DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', 'Synthetic: another question.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [$this->officer, $this->case],
    ));
    expect(irqOwner(fn () => DB::insert(
        "INSERT INTO messaging.information_requests (case_id, message_id, requested_by, reminders_sent, ended_at, outcome) VALUES (?, ?, ?, 1, clock_timestamp(), 'cancelled')",
        [$this->case, $other, $this->officer],
    )))->toBe('SQLSTATE 23514');
});

it('lets staff who can see the case read its requests, and nobody else', function () {
    $elsewhere = irqStaff('Officer Elsewhere Irq', 'case_officer', IRQ_OFFICE_B);
    irqRequest($this->officer, $this->case);

    expect($this->asRole('gms_staff', $this->supervisor, fn () => DB::scalar('SELECT count(*) FROM messaging.information_requests')))->toBe(1)
        ->and($this->asRole('gms_staff', $elsewhere, fn () => DB::scalar('SELECT count(*) FROM messaging.information_requests')))->toBe(0)
        ->and($this->isDenied(fn () => $this->asRole('gms_citizen', null, fn () => DB::select('SELECT * FROM messaging.information_requests'))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_staff', $this->officer, fn () => DB::update('UPDATE messaging.information_requests SET reminders_sent = 1, last_reminder_at = now()'))))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('gms_citizen', 'messaging.request_information(uuid, text, text, inet)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('gms_staff', 'citizen.provide_information(uuid, text, text, text)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('gms_staff', 'citizen.open_information_request(uuid, text)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('gms_worker', 'messaging.request_information(uuid, text, text, inet)', 'EXECUTE')"))->toBeFalse();
});

it('keeps the request when the case is tombstoned, with the question cleared', function () {
    $request = irqRequest($this->officer, $this->case);
    irqProvide($this->case, $this->proof);
    irqForce($this->case, ['state' => 'closed', 'closure_reason' => 'withdrawn', 'closed_at' => now()]);
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$this->case]);

    $row = irqRow($request);
    expect(DB::scalar('SELECT body FROM messaging.messages WHERE id = ?', [$row->message_id]))->toBeNull()
        ->and(DB::scalar('SELECT body FROM messaging.messages WHERE id = ?', [$row->answer_message_id]))->toBeNull()
        ->and($row->outcome)->toBe('answered');
});
