<?php

use App\Actions\Intake\RegisterCase;
use App\Domain\Intake\Submission;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Case threads and public messages (issue #133; domain-model.md §3.3;
| data-model.md §3.4). Synthetic texts only.
*/

const MSG_TEXT = 'Synthetic: when will the permit office reply?';

function msgStaff(string $name, string $role): string
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return $id;
}

/** @return array{0: string, 1: string} case id and proof */
function msgRegister(string $pin = '492107'): array
{
    $registered = app(RegisterCase::class)->handle(new Submission(
        channel: 'web', locale: 'om', description: 'Synthetic test complaint about a delayed permit.', descriptionLanguage: 'en',
    ), $pin);

    return [$registered->caseId, $registered->proof];
}

/** Run as $role (with $staffId for staff) and keep what it did; 'SQLSTATE …' when refused. */
function msgAs(string $role, ?string $staffId, Closure $callback): mixed
{
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE '.$role);
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId ?? '']);
        $result = $callback();
        DB::statement('RESET ROLE');
        DB::commit();

        return $result;
    } catch (QueryException $e) {
        DB::rollBack();

        return 'SQLSTATE '.$e->getCode();
    }
}

function msgCitizenPost(string $caseId, string $proof, string $body = MSG_TEXT, ?string $language = 'en'): mixed
{
    return msgAs('gms_citizen', null, fn () => DB::scalar('SELECT citizen.post_message(?::uuid, ?, ?, ?)', [$caseId, $proof, $body, $language]));
}

function msgStaffPost(string $staffId, string $caseId, string $body = MSG_TEXT, ?string $ip = '192.0.2.10'): mixed
{
    return msgAs('gms_staff', $staffId, fn () => DB::scalar("SELECT messaging.post_message(?::uuid, ?, 'am', ?::inet)", [$caseId, $body, $ip]));
}

/** @return list<object> */
function msgCitizenRead(string $caseId, string $proof): mixed
{
    return msgAs('gms_citizen', null, fn () => DB::select('SELECT * FROM citizen.case_messages(?::uuid, ?)', [$caseId, $proof]));
}

function msgClose(string $caseId, string $closedAgo): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = 'closed', closure_reason = 'withdrawn', closed_at = now() - ?::interval WHERE id = ?",
        [$closedAgo, $caseId],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Msg');
    $this->approver = $this->staff('Approver Msg');
    $this->officer = msgStaff('Officer Msg', 'case_officer');
    [$this->case, $this->proof] = msgRegister();
});

it('carries a conversation between the citizen and the case staff in one thread', function () {
    $first = msgCitizenPost($this->case, $this->proof);
    $reply = msgStaffPost($this->officer, $this->case, 'Synthetic: we have asked the permit office.');

    expect($first)->toBeString()->and($reply)->toBeString()
        ->and(DB::scalar('SELECT count(*) FROM messaging.threads WHERE case_id = ?', [$this->case]))->toBe(1);

    $thread = msgCitizenRead($this->case, $this->proof);
    expect(array_map(fn ($m) => [$m->author_kind, $m->author_role, $m->body, $m->language], $thread))->toBe([
        ['citizen', null, MSG_TEXT, 'en'],
        ['staff', 'case_officer', 'Synthetic: we have asked the permit office.', 'am'],
    ])->and(array_keys((array) $thread[0]))->toBe(['id', 'author_kind', 'author_role', 'body', 'language', 'created_at']);
});

it('marks the staff messages read when the citizen reads, and the citizen messages when staff mark them', function () {
    msgCitizenPost($this->case, $this->proof);
    msgStaffPost($this->officer, $this->case);

    $read = fn (string $kind) => DB::scalar('SELECT read_at IS NOT NULL FROM messaging.messages WHERE case_id = ? AND author_kind = ?', [$this->case, $kind]);
    expect([$read('citizen'), $read('staff')])->toBe([false, false]);

    expect(msgAs('gms_staff', $this->officer, fn () => DB::scalar('SELECT messaging.mark_read(?::uuid)', [$this->case])))->toBe(1)
        ->and([$read('citizen'), $read('staff')])->toBe([true, false]);

    msgCitizenRead($this->case, $this->proof);
    expect([$read('citizen'), $read('staff')])->toBe([true, true]);
});

it('audits each message without its text, with the staff address only', function () {
    msgCitizenPost($this->case, $this->proof);
    msgStaffPost($this->officer, $this->case);

    $events = DB::select("SELECT actor_kind, actor_role, data, host(source_ip) AS ip FROM audit.events WHERE case_id = ? AND action = 'message.posted' ORDER BY id", [$this->case]);
    expect(array_map(fn ($e) => [$e->actor_kind, $e->actor_role, json_decode($e->data, true), $e->ip], $events))->toBe([
        ['citizen', null, ['author_kind' => 'citizen'], null],
        ['staff', 'case_officer', ['author_kind' => 'staff'], '192.0.2.10'],
    ])->and(DB::scalar("SELECT count(*) FROM audit.events WHERE data::text LIKE '%Synthetic:%'"))->toBe(0);
});

it('needs the proof of this very case', function () {
    [$other, $otherProof] = msgRegister('777123');
    msgCitizenPost($other, $otherProof, 'Synthetic: a message on the other case.');

    expect(msgCitizenPost($this->case, $otherProof))->toBe('SQLSTATE P0002')
        ->and(msgCitizenRead($this->case, $otherProof))->toBe('SQLSTATE P0002')
        ->and(msgCitizenPost($this->case, 'r.1.x'))->toBe('SQLSTATE P0002')
        ->and(msgCitizenRead($this->case, $this->proof))->toBe([]);
});

it('checks the text and its language', function () {
    expect(msgCitizenPost($this->case, $this->proof, '   '))->toBe('SQLSTATE 23514')
        ->and(msgCitizenPost($this->case, $this->proof, str_repeat('a', 4001)))->toBe('SQLSTATE 23514')
        ->and(msgCitizenPost($this->case, $this->proof, str_repeat('a', 4000)))->toBeString()->not->toStartWith('SQLSTATE')
        ->and(msgCitizenPost($this->case, $this->proof, MSG_TEXT, 'fr'))->toBe('SQLSTATE 22023')
        ->and(msgCitizenPost($this->case, $this->proof, MSG_TEXT, null))->toBe('SQLSTATE 22023')
        ->and(DB::scalar('SELECT body FROM messaging.messages WHERE case_id = ?', [$this->case]))->toBe(str_repeat('a', 4000));
});

it('trims the text', function () {
    msgCitizenPost($this->case, $this->proof, "  \n".MSG_TEXT.'  ');

    expect(DB::scalar('SELECT body FROM messaging.messages WHERE case_id = ?', [$this->case]))->toBe(MSG_TEXT);
});

it('lets the citizen write for the reopen period after closure, and not after', function () {
    msgClose($this->case, '89 days');
    expect(msgCitizenPost($this->case, $this->proof))->not->toStartWith('SQLSTATE');

    msgClose($this->case, '91 days');
    expect(msgCitizenPost($this->case, $this->proof))->toBe('SQLSTATE 55000')
        ->and(msgCitizenRead($this->case, $this->proof))->toHaveCount(1);
});

it('takes at most 20 citizen messages a local day per case', function () {
    msgStaffPost($this->officer, $this->case);
    msgStaffPost($this->officer, $this->case);
    foreach (range(1, 20) as $n) {
        expect(msgCitizenPost($this->case, $this->proof, "Synthetic message {$n}."))->not->toStartWith('SQLSTATE');
    }

    expect(msgCitizenPost($this->case, $this->proof))->toBe('SQLSTATE 53400')
        ->and(msgStaffPost($this->officer, $this->case))->not->toStartWith('SQLSTATE');
});

it('lets only the case staff post, and only on cases they can see', function () {
    $translator = msgStaff('Translator Msg', 'translator');
    $supervisor = msgStaff('Supervisor Msg', 'supervisor');
    $outsider = $this->staff('Outsider Msg');
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'case_officer', 'office', ?, ?, ?)",
        [$outsider, '00000000-0000-7000-8000-0000000005f1', $this->granter, $this->approver]);
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$outsider, '00000000-0000-7000-8000-0000000005f1']);
    $excluded = msgStaff('Excluded Msg', 'case_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'reported_official')", [$this->case, $excluded]);

    expect(msgStaffPost($translator, $this->case))->toBe('SQLSTATE 42501')
        ->and(msgStaffPost($outsider, $this->case))->toBe('SQLSTATE P0002')
        ->and(msgStaffPost($excluded, $this->case))->toBe('SQLSTATE P0002')
        ->and(msgStaffPost($supervisor, $this->case))->not->toStartWith('SQLSTATE')
        ->and(msgAs('gms_staff', $translator, fn () => DB::scalar('SELECT messaging.mark_read(?::uuid)', [$this->case])))->toBe('SQLSTATE 42501')
        ->and(DB::scalar('SELECT author_role FROM messaging.messages WHERE case_id = ?', [$this->case]))->toBe('supervisor');
});

it('shows the messages to staff who can see the case, and to nobody else', function () {
    msgCitizenPost($this->case, $this->proof);
    $outsider = $this->staff('Outsider Msg');
    $excluded = msgStaff('Excluded Msg', 'case_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'reported_official')", [$this->case, $excluded]);

    $count = fn (string $staff) => msgAs('gms_staff', $staff, fn () => [
        (int) DB::scalar('SELECT count(*) FROM messaging.threads'),
        (int) DB::scalar('SELECT count(*) FROM messaging.messages'),
    ]);

    expect($count($this->officer))->toBe([1, 1])
        ->and($count($outsider))->toBe([0, 0])
        ->and($count($excluded))->toBe([0, 0])
        ->and(msgAs('gms_citizen', null, fn () => DB::select('SELECT * FROM messaging.messages')))->toStartWith('SQLSTATE 42501')
        ->and(msgAs('gms_staff', $this->officer, fn () => DB::insert(
            "INSERT INTO messaging.messages (thread_id, case_id, author_kind, body, language) SELECT id, case_id, 'citizen', 'x', 'en' FROM messaging.threads",
        )))->toBe('SQLSTATE 42501')
        ->and(msgAs('gms_staff', $this->officer, fn () => DB::update('UPDATE messaging.messages SET read_at = now()')))->toBe('SQLSTATE 42501');
});

it('keeps each case its own thread, also after a merge', function () {
    [$other, $otherProof] = msgRegister('777123');
    msgCitizenPost($this->case, $this->proof, 'Synthetic: first filer.');
    msgCitizenPost($other, $otherProof, 'Synthetic: second filer.');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'merged', closed_at = now(), primary_case_id = ? WHERE id = ?", [$other, $this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect(array_map(fn ($m) => $m->body, msgCitizenRead($this->case, $this->proof)))->toBe(['Synthetic: first filer.'])
        ->and(array_map(fn ($m) => $m->body, msgCitizenRead($other, $otherProof)))->toBe(['Synthetic: second filer.']);
});

it('never changes or deletes a message, and sets read_at once', function () {
    msgCitizenPost($this->case, $this->proof);
    msgAs('gms_staff', $this->officer, fn () => DB::scalar('SELECT messaging.mark_read(?::uuid)', [$this->case]));

    $try = fn (string $sql) => msgAs('gms_owner', null, fn () => DB::statement($sql));
    expect($try("UPDATE messaging.messages SET body = 'Changed text.'"))->toBe('SQLSTATE 55000')
        ->and($try("UPDATE messaging.messages SET language = 'am'"))->toBe('SQLSTATE 55000')
        ->and($try('UPDATE messaging.messages SET read_at = now() + interval \'1 hour\''))->toBe('SQLSTATE 55000')
        ->and($try("UPDATE messaging.messages SET author_kind = 'system'"))->toBe('SQLSTATE 55000')
        ->and($try('UPDATE messaging.messages SET body = NULL, language = NULL'))->toBe('SQLSTATE 55000')
        ->and($try('DELETE FROM messaging.messages'))->toBe('SQLSTATE 55000')
        ->and($try('DELETE FROM messaging.threads'))->toBe('SQLSTATE 55000')
        ->and($try("INSERT INTO messaging.messages (thread_id, case_id, author_kind, body, language) SELECT id, case_id, 'staff', 'Synthetic.', 'en' FROM messaging.threads"))->toBe('SQLSTATE 23514')
        ->and($try("INSERT INTO messaging.messages (thread_id, case_id, author_kind, author_staff_id, author_role, body, language) SELECT id, case_id, 'citizen', '{$this->officer}', 'case_officer', 'Synthetic.', 'en' FROM messaging.threads"))->toBe('SQLSTATE 23514');
});

it('clears the texts when the case is tombstoned, and takes no more messages', function () {
    msgCitizenPost($this->case, $this->proof);
    msgStaffPost($this->officer, $this->case);
    msgClose($this->case, '1 day');
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$this->case]);

    expect(DB::select('SELECT body, language FROM messaging.messages WHERE case_id = ?', [$this->case]))
        ->toEqual([(object) ['body' => null, 'language' => null], (object) ['body' => null, 'language' => null]])
        ->and(msgStaffPost($this->officer, $this->case))->toBe('SQLSTATE P0002');
});
