<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Interim replies and extensions (issue #125; sla-escalation.md §3;
| data-model.md §11 item 12). Synthetic cases and texts only.
*/

const SEX_TEXT = 'Synthetic: we are waiting for the land office to reply.';

function sexStaff(string $name, string $role): string
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return $id;
}

/** A case registered at a local time, as test set-up. */
function sexCase(string $local = '2026-09-11 10:00'): string
{
    $at = CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc()->toIso8601ZuluString();
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, created_at, state_changed_at) VALUES (?, ?, ?) RETURNING id',
        ['GMS-2019-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT), $at, $at],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

function sexMove(string $caseId, string $state, string $local): void
{
    $at = CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc()->toIso8601ZuluString();
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, state_changed_at = ?, closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $at, $state === 'closed' ? 'withdrawn' : null, $state === 'closed' ? $at : null, $caseId],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** Run $callback as gms_staff for $staffId; its result or 'SQLSTATE …'. Always rolled back. */
function sexTry(?string $staffId, Closure $callback): mixed
{
    return test()->asRole('gms_staff', $staffId, function () use ($callback): mixed {
        try {
            return $callback();
        } catch (QueryException $e) {
            return 'SQLSTATE '.$e->getCode();
        }
    });
}

/** Run $callback as gms_staff for $staffId and keep what it did. */
function sexDo(string $staffId, Closure $callback): mixed
{
    DB::statement('SET LOCAL ROLE gms_staff');
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);
    try {
        return $callback();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function sexReply(string $staffId, string $caseId, string $newDate): mixed
{
    return sexDo($staffId, fn () => DB::scalar(
        "SELECT sla.send_interim_reply(?::uuid, 'waiting_other_office', ?, 'am', ?::date, NULL)",
        [$caseId, SEX_TEXT, $newDate],
    ));
}

function sexApprove(string $staffId, string $replyId, bool $stepUp = false, bool $keep = true): mixed
{
    $run = function () use ($replyId, $stepUp) {
        if ($stepUp) {
            DB::select("SELECT access.record_step_up('sla.extension_approve', (SELECT case_id FROM sla.interim_replies WHERE id = ?))", [$replyId]);
        }

        return DB::scalar('SELECT sla.approve_extension(?::uuid, NULL)', [$replyId]);
    };

    return $keep ? sexDo($staffId, $run) : sexTry($staffId, $run);
}

function sexClock(string $caseId): object
{
    return DB::selectOne(
        "SELECT to_char(original_due_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI:SS') AS original,
                to_char(due_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI:SS') AS due,
                extension_days, met_original, stopped_at <= due_at AS met_extended, stopped_at
         FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution' ORDER BY generation DESC LIMIT 1",
        [$caseId],
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sex');
    $this->approver = $this->staff('Approver Sex');
    $this->officer = sexStaff('Officer Sex', 'case_officer');
    $this->supervisor = sexStaff('Supervisor Sex', 'supervisor');
    $this->head = sexStaff('Office Head Sex', 'office_head');
    $this->l3 = sexStaff('Grievance Head Sex', 'grievance_office_head');
    $this->case = sexCase(); // resolution due 2026-10-02
});

it('moves the deadline after an interim reply and a supervisor approval, never the original', function () {
    $reply = sexReply($this->officer, $this->case, '2026-10-12');
    $ext = sexApprove($this->supervisor, $reply);

    expect(sexClock($this->case))->original->toBe('2026-10-02 23:59:59')->due->toBe('2026-10-12 23:59:59')->extension_days->toBe(10)
        ->and(DB::selectOne('SELECT seq, days, approver_level, approved_by, step_up_grant_id FROM sla.extensions WHERE id = ?', [$ext]))
        ->toEqual((object) ['seq' => 1, 'days' => 10, 'approver_level' => 'supervisor', 'approved_by' => $this->supervisor, 'step_up_grant_id' => null]);

    $sent = DB::selectOne("SELECT actor_role, case_id, data FROM audit.events WHERE action = 'sla.interim_reply_sent'");
    $approved = DB::selectOne("SELECT actor_role, data FROM audit.events WHERE action = 'sla.extension_approved'");
    expect($sent->actor_role)->toBe('case_officer')->and($sent->case_id)->toBe($this->case)
        ->and(json_decode($sent->data, true))->toBe(['language' => 'am', 'reason_code' => 'waiting_other_office', 'new_due_date' => '2026-10-12'])
        ->and(json_decode($approved->data, true))->toMatchArray(['seq' => 1, 'days' => 10, 'level' => 'supervisor']);
});

it('cannot extend without an interim reply (rule 6, data-model §11)', function () {
    $clock = DB::scalar("SELECT id FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'", [$this->case]);

    expect(fn () => DB::insert(
        "INSERT INTO sla.extensions (clock_id, seq, days, approved_by, approver_level) VALUES (?, 1, 5, ?, 'supervisor')",
        [$clock, $this->supervisor],
    ))->toThrow(QueryException::class, 'interim_reply_id');
});

it('needs the office head with step-up for the second extension and L3 beyond the maximum (rule 6)', function () {
    sexApprove($this->supervisor, sexReply($this->officer, $this->case, '2026-10-12'));
    $second = sexReply($this->officer, $this->case, '2026-10-20');

    expect(sexApprove($this->supervisor, $second, true, false))->toBe('SQLSTATE 42501')
        ->and(sexApprove($this->head, $second, false, false))->toBe('SQLSTATE 42501');
    sexApprove($this->head, $second, true);

    $third = sexReply($this->officer, $this->case, '2026-10-25');
    expect(sexApprove($this->head, $third, true, false))->toBe('SQLSTATE 42501')
        ->and(sexApprove($this->l3, $third, false, false))->toBe('SQLSTATE 42501');
    sexApprove($this->l3, $third, true);

    expect(DB::select('SELECT seq, approver_level, step_up_grant_id IS NOT NULL AS stepped FROM sla.extensions ORDER BY seq'))
        ->toEqual([
            (object) ['seq' => 1, 'approver_level' => 'supervisor', 'stepped' => false],
            (object) ['seq' => 2, 'approver_level' => 'office_head', 'stepped' => true],
            (object) ['seq' => 3, 'approver_level' => 'l3', 'stepped' => true],
        ])
        ->and(sexClock($this->case))->due->toBe('2026-10-25 23:59:59')->extension_days->toBe(23)->original->toBe('2026-10-02 23:59:59');
});

it('refuses an extension beyond the maximum without L3 at the database (data-model §11)', function () {
    sexApprove($this->supervisor, sexReply($this->officer, $this->case, '2026-10-12'));
    sexApprove($this->head, sexReply($this->officer, $this->case, '2026-10-20'), true);
    $third = sexReply($this->officer, $this->case, '2026-10-25');
    $clock = DB::scalar("SELECT id FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'", [$this->case]);
    $grant = DB::scalar("INSERT INTO access.step_up_grants (staff_user_id, action, case_id, granted_at, expires_at) VALUES (?, 'sla.extension_approve', ?, now(), now() + interval '5 minutes') RETURNING id", [$this->head, $this->case]);

    expect(fn () => DB::insert(
        "INSERT INTO sla.extensions (clock_id, interim_reply_id, seq, days, approved_by, approver_level, step_up_grant_id) VALUES (?, ?, 3, 5, ?, 'office_head', ?)",
        [$clock, $third, $this->head, $grant],
    ))->toThrow(QueryException::class, 'only the Grievance Office head extends');
});

it('keeps "met the original deadline" false after an extension (rule 7, data-model §11)', function () {
    sexApprove($this->supervisor, sexReply($this->officer, $this->case, '2026-10-12'));
    sexMove($this->case, 'investigation', '2026-09-12 10:00');
    sexMove($this->case, 'pending_approval', '2026-10-08 10:00');
    sexMove($this->case, 'resolved', '2026-10-09 10:00');

    expect(sexClock($this->case))->met_original->toBeFalse()->met_extended->toBeTrue()
        ->and(fn () => DB::update("UPDATE sla.case_clocks SET met_original = true WHERE case_id = ? AND kind = 'resolution'", [$this->case]))
        ->toThrow(QueryException::class, 'a stopped clock never changes');
});

it('lets nobody approve their own interim reply', function () {
    $reply = sexReply($this->supervisor, $this->case, '2026-10-12');

    expect(sexApprove($this->supervisor, $reply, false, false))->toBe('SQLSTATE 42501');
    expect(fn () => DB::insert(
        "INSERT INTO sla.extensions (clock_id, interim_reply_id, seq, days, approved_by, approver_level) SELECT clock_id, id, 1, 10, sent_by, 'supervisor' FROM sla.interim_replies WHERE id = ?",
        [$reply],
    ))->toThrow(QueryException::class, 'does not approve it');
});

it('checks the new date, one open reply at a time, and the reason and text', function () {
    $send = fn (string $date, string $reason = 'complex_matter', string $text = SEX_TEXT) => sexTry($this->officer, fn () => DB::scalar(
        "SELECT sla.send_interim_reply(?::uuid, ?, ?, 'om', ?::date, NULL)",
        [$this->case, $reason, $text, $date],
    ));

    expect($send('2026-10-02'))->toBe('SQLSTATE 22023')
        ->and($send('2026-10-24'))->toBe('SQLSTATE 22023')
        ->and($send('2026-10-23'))->toBeString()->not->toStartWith('SQLSTATE')
        ->and($send('2026-10-10', 'because'))->toBe('SQLSTATE 23514')
        ->and($send('2026-10-10', 'complex_matter', 'Too short'))->toBe('SQLSTATE 23514');

    sexReply($this->officer, $this->case, '2026-10-12');
    expect($send('2026-10-13'))->toBe('SQLSTATE 55000');
});

it('refuses staff who cannot see the case or lack the role, and clocks that have stopped', function () {
    $noScope = $this->staff('No Scope Sex');
    DB::insert("INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'case_officer', 'region', ?, ?)", [$noScope, $this->granter, $this->approver]);
    $translator = sexStaff('Translator Sex', 'translator');
    $reply = sexReply($this->officer, $this->case, '2026-10-12');
    $send = fn (string $staff) => sexTry($staff, fn () => DB::scalar("SELECT sla.send_interim_reply(?::uuid, 'high_volume', ?, 'en', '2026-10-12', NULL)", [$this->case, SEX_TEXT]));

    expect($send($noScope))->toBe('SQLSTATE P0002')
        ->and($send($translator))->toBe('SQLSTATE 42501')
        ->and(sexTry($noScope, fn () => DB::scalar('SELECT count(*) FROM sla.interim_replies')))->toBe(0)
        ->and(sexTry($this->supervisor, fn () => DB::scalar('SELECT count(*) FROM sla.interim_replies')))->toBe(1)
        ->and(sexTry($this->supervisor, fn () => DB::update('UPDATE sla.interim_replies SET new_due_date = new_due_date + 1')))->toBe('SQLSTATE 42501');

    sexMove($this->case, 'closed', '2026-09-20 10:00');
    expect(sexApprove($this->supervisor, $reply, false, false))->toBe('SQLSTATE 55000')
        ->and($send($this->officer))->toBe('SQLSTATE 55000');
});

it('refuses a reply whose date the deadline has already passed, after a pause', function () {
    $reply = sexReply($this->officer, $this->case, '2026-10-04');
    sexMove($this->case, 'investigation', '2026-09-12 10:00');
    sexMove($this->case, 'awaiting_citizen', '2026-09-14 10:00');
    sexMove($this->case, 'investigation', '2026-09-17 10:00'); // three days paused: due 2026-10-05

    expect(sexApprove($this->supervisor, $reply, false, false))->toBe('SQLSTATE 55000');
});

it('approves a reply once, and only a supervisor approves the first', function () {
    $other = sexStaff('Officer Two Sex', 'case_officer');
    $reply = sexReply($this->officer, $this->case, '2026-10-12');

    expect(sexApprove($other, $reply, false, false))->toBe('SQLSTATE 42501');
    sexApprove($this->supervisor, $reply);
    expect(sexApprove($this->supervisor, $reply, false, false))->toBe('SQLSTATE 55000');
});

it('holds the level rule and the stopped clock at the database', function () {
    $reply = sexReply($this->officer, $this->case, '2026-10-12');
    $insert = fn (string $level) => fn () => DB::transaction(fn () => DB::insert(
        'INSERT INTO sla.extensions (clock_id, interim_reply_id, seq, days, approved_by, approver_level) SELECT clock_id, id, 1, 10, ?, ? FROM sla.interim_replies WHERE id = ?',
        [$this->head, $level, $reply],
    ));

    expect($insert('office_head'))->toThrow(QueryException::class, 'extensions_level');

    sexMove($this->case, 'closed', '2026-09-20 10:00');
    expect($insert('supervisor'))->toThrow(QueryException::class, 'a stopped clock is not extended');
});

it('never changes an interim reply', function () {
    $reply = sexReply($this->officer, $this->case, '2026-10-12');
    expect(fn () => DB::update("UPDATE sla.interim_replies SET reason_code = 'high_volume' WHERE id = ?", [$reply]))
        ->toThrow(QueryException::class, 'never changed or deleted');
});

it('never deletes an extension', function () {
    $ext = sexApprove($this->supervisor, sexReply($this->officer, $this->case, '2026-10-12'));
    expect(fn () => DB::delete('DELETE FROM sla.extensions WHERE id = ?', [$ext]))
        ->toThrow(QueryException::class, 'never changed or deleted');
});

it('clears the explanation when the case is tombstoned', function () {
    $reply = sexReply($this->officer, $this->case, '2026-10-12');
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->case]);

    expect(DB::selectOne('SELECT explanation, explanation_language, reason_code FROM sla.interim_replies WHERE id = ?', [$reply]))
        ->toEqual((object) ['explanation' => null, 'explanation_language' => null, 'reason_code' => 'waiting_other_office']);
});
