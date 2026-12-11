<?php

use App\Actions\Cases\AddInternalNote;
use App\Actions\Cases\ListInternalNotes;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Internal notes (issue #190; domain-model.md §3.1; Q63). Synthetic staff,
| cases and texts only. The case's lead office is A.
*/

const IN_OFFICE_A = '00000000-0000-7000-8000-0000000006a1';
const IN_OFFICE_B = '00000000-0000-7000-8000-0000000006b1';
const IN_NOTE = 'Synthetic: called the land office; they will send the file next week.';

/** A staff member with one role, scoped to one office or to the region (null). */
function inStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function inAdd(StaffUser $user, ?string $case = null, string $body = IN_NOTE, string $language = 'am'): string
{
    return (new AddInternalNote)->handle($user, $case ?? test()->case, $body, $language, '192.0.2.20');
}

/** The notes as the person sees them through RLS, as gms_staff. */
function inList(StaffUser $user, ?string $case = null): array
{
    return test()->asRole('gms_staff', $user->id, fn () => (new ListInternalNotes)->handle($user, $case ?? test()->case));
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function inState(string $sql, array $bindings = [], ?string $role = null): string
{
    DB::beginTransaction();
    try {
        if ($role !== null) {
            DB::statement('SET LOCAL ROLE '.$role);
        }
        DB::statement($sql, $bindings);
        DB::rollBack();

        return '';
    } catch (QueryException $e) {
        DB::rollBack();

        return (string) $e->getCode();
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter In');
    $this->approver = $this->staff('Approver In');
    foreach ([IN_OFFICE_A => 'OFF-IN-A', IN_OFFICE_B => 'OFF-IN-B'] as $id => $code) {
        DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, ?, 'Synthetic office')", [$id, $code]);
    }
    $this->case = $this->case('GMS-2019-001501', IN_OFFICE_A);
    $this->officer = inStaff('Officer In', 'case_officer', IN_OFFICE_A);
    $this->supervisor = inStaff('Supervisor In', 'supervisor');
});

it('adds a note with its author, role and language, oldest first, and audits it without its text', function () {
    $first = inAdd($this->officer, body: "  \n".IN_NOTE."\n ");
    $second = inAdd($this->supervisor, body: 'Synthetic: agreed, wait for the file.', language: 'en');

    $notes = inList($this->supervisor);

    expect(array_map(fn (array $n): array => array_diff_key($n, ['created_at' => true]), $notes))->toBe([
        ['id' => $first, 'author_staff_id' => $this->officer->id, 'author_name' => 'Officer In', 'author_role' => 'case_officer',
            'body' => IN_NOTE, 'language' => 'am'],
        ['id' => $second, 'author_staff_id' => $this->supervisor->id, 'author_name' => 'Supervisor In', 'author_role' => 'supervisor',
            'body' => 'Synthetic: agreed, wait for the file.', 'language' => 'en'],
    ])
        ->and($notes[0]['created_at'] <= $notes[1]['created_at'])->toBeTrue();

    $event = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, case_id, subject, data, source_ip::text AS ip FROM audit.events WHERE action = 'note.added' ORDER BY id LIMIT 1");
    expect((array) $event)->toBe([
        'actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => 'case_officer', 'case_id' => $this->case,
        'subject' => 'cases.internal_notes:'.$first, 'data' => '{}', 'ip' => '192.0.2.20/32',
    ]);
});

it('refuses an empty or long note, or one without a known language', function (string $body, string $language) {
    expect(fn () => inAdd($this->officer, body: $body, language: $language))->toThrow(InvalidArgumentException::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.internal_notes'))->toBe(0);
})->with([
    'blank' => [" \t\n", 'am'],
    'too long' => [str_repeat('a', 4001), 'en'],
    'no such language' => [IN_NOTE, 'fr'],
]);

it('takes a note of exactly 4000 characters', function () {
    inAdd($this->officer, body: str_repeat('ሀ', 4000));

    expect(DB::scalar('SELECT char_length(body) FROM cases.internal_notes'))->toBe(4000);
});

it('lets only the staff who handle cases write, and only on cases they can see', function () {
    $translator = inStaff('Translator In', 'translator');
    $elsewhere = inStaff('Officer B In', 'case_officer', IN_OFFICE_B);
    $excluded = inStaff('Supervisor Excluded In', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);
    inAdd($this->officer);

    expect(fn () => inAdd($translator))->toThrow(TransitionRefused::class)
        ->and(fn () => inAdd($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => inAdd($excluded))->toThrow(CaseNotFound::class)
        ->and(fn () => inList($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => inList($excluded))->toThrow(CaseNotFound::class)
        ->and(inList($this->officer))->toHaveCount(1);

    // the table itself shows only the notes of visible cases
    $count = fn (StaffUser $user): int => test()->asRole('gms_staff', $user->id, fn () => (int) DB::scalar('SELECT count(*) FROM cases.internal_notes'));
    expect($count($this->officer))->toBe(1)
        ->and($count($elsewhere))->toBe(0)
        ->and($count($excluded))->toBe(0);

    foreach (['triage_officer', 'office_head', 'appellate_officer', 'grievance_office_head', 'independent_queue_handler'] as $role) {
        expect(DB::scalar('SELECT author_role FROM cases.internal_notes WHERE id = ?', [inAdd(inStaff("Staff {$role}", $role))]))->toBe($role);
    }
});

it('never changes or deletes a note, even for the owner', function () {
    $note = inAdd($this->officer);

    expect(inState("UPDATE cases.internal_notes SET body = 'Synthetic: changed.' WHERE id = ?", [$note]))->toBe('55000')
        ->and(inState("UPDATE cases.internal_notes SET language = 'en' WHERE id = ?", [$note]))->toBe('55000')
        ->and(inState('UPDATE cases.internal_notes SET author_staff_id = ? WHERE id = ?', [$this->supervisor->id, $note]))->toBe('55000')
        ->and(inState("UPDATE cases.internal_notes SET author_role = 'supervisor' WHERE id = ?", [$note]))->toBe('55000')
        ->and(inState('UPDATE cases.internal_notes SET created_at = now() WHERE id = ?', [$note]))->toBe('55000')
        ->and(inState('UPDATE cases.internal_notes SET body = NULL, language = NULL WHERE id = ?', [$note]))->toBe('55000')
        ->and(inState('DELETE FROM cases.internal_notes WHERE id = ?', [$note]))->toBe('55000');
});

it('keeps a note whole in the table itself', function () {
    $insert = "INSERT INTO cases.internal_notes (case_id, author_staff_id, author_role, body, language) VALUES (?, ?, 'case_officer', ?, ?)";

    expect(inState($insert, [$this->case, $this->officer->id, str_repeat('a', 4001), 'en']))->toBe('23514')
        ->and(inState($insert, [$this->case, $this->officer->id, ' ', 'en']))->toBe('23514')
        ->and(inState($insert, [$this->case, $this->officer->id, null, 'en']))->toBe('23514')
        ->and(inState($insert, [$this->case, $this->officer->id, IN_NOTE, null]))->toBe('23514')
        ->and(inState($insert, [$this->case, $this->officer->id, IN_NOTE, 'en']))->toBe('');
});

it('clears the texts when the case is tombstoned, and takes no more notes', function () {
    inAdd($this->officer);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now() WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$this->case]);

    expect(DB::select('SELECT body, language, author_role FROM cases.internal_notes'))
        ->toEqual([(object) ['body' => null, 'language' => null, 'author_role' => 'case_officer']])
        ->and(fn () => inAdd($this->supervisor))->toThrow(CaseNotFound::class)
        ->and(inList($this->supervisor)[0]['body'])->toBeNull();
});

it('keeps notes from every role but the case staff, and from the citizen functions', function () {
    inAdd($this->officer);

    foreach (['gms_citizen', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
        expect(inState('SELECT * FROM cases.internal_notes', role: $role))->toBe('42501')
            ->and(inState("SELECT cases.add_internal_note(?::uuid, 'x', 'en', NULL)", [$this->case], $role))->toBe('42501');
    }

    expect(inState("INSERT INTO cases.internal_notes (case_id, author_staff_id, author_role, body, language) VALUES (?, ?, 'case_officer', 'x', 'en')",
        [$this->case, $this->officer->id], 'gms_staff'))->toBe('42501')
        ->and(DB::scalar(
            "SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname = 'citizen' AND p.prosrc LIKE '%internal_notes%'"
        ))->toBe(0);
});
