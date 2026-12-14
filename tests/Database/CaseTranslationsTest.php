<?php

use App\Actions\Cases\ListCaseTranslations;
use App\Actions\Cases\ListTranslationQueue;
use App\Actions\Cases\RequestTranslation;
use App\Actions\Cases\SubmitTranslation;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Translations of citizen text for staff (issue #196; i18n.md §3.1; A19;
| Q66). Synthetic staff, cases and texts only; the "Harari" and other
| texts are placeholders, not real translations. The case's lead office
| is A; its description is in Harari.
*/

const CTT_OFFICE_A = '00000000-0000-7000-8000-0000000009a1';
const CTT_OFFICE_B = '00000000-0000-7000-8000-0000000009b1';
const CTT_DESCRIPTION = 'Synthetic Harari placeholder: the water point has been closed for a month.';
const CTT_TEXT = 'Synthetic: the water point has been closed for a month.';

/** A staff member with one role, scoped to one office or to the region (null). */
function cttStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** A translator (or language reviewer) for one locale, with no case scope. */
function cttTranslator(string $name, string $locale, string $role = 'translator'): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_locale, granted_by, approved_by) VALUES (?, ?, 'locale', ?, ?, ?)",
        [$id, $role, $locale, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

function cttMessage(string $body, string $language, string $kind = 'citizen', ?string $case = null): string
{
    return (string) DB::scalar(
        'SELECT messaging.append(c, ?, ?, ?, ?, ?, NULL) FROM cases.cases c WHERE c.id = ?',
        [$kind, $kind === 'staff' ? test()->officer->id : null, $kind === 'staff' ? 'case_officer' : null, $body, $language, $case ?? test()->case],
    );
}

function cttRequest(StaffUser $user, string $target = 'am', string $kind = 'case_description', ?string $source = null, ?string $case = null): string
{
    $case ??= test()->case;

    return (new RequestTranslation)->handle($user, $case, $kind, $source ?? $case, $target, '192.0.2.50');
}

function cttSubmit(StaffUser $user, string $request, string $text = CTT_TEXT): string
{
    return (new SubmitTranslation)->handle($user, $request, $text, '192.0.2.51');
}

function cttQueue(StaffUser $user): array
{
    return test()->asRole('gms_staff', $user->id, fn () => (new ListTranslationQueue)->handle($user));
}

function cttList(StaffUser $user, ?string $case = null): array
{
    return test()->asRole('gms_staff', $user->id, fn () => (new ListCaseTranslations)->handle($user, $case ?? test()->case));
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function cttState(string $sql, array $bindings = [], ?string $role = null): string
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

function cttTombstone(string $case): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$case]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Tr');
    $this->approver = $this->staff('Approver Tr');
    foreach ([CTT_OFFICE_A => 'OFF-TR-A', CTT_OFFICE_B => 'OFF-TR-B'] as $id => $code) {
        DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, ?, 'Synthetic office')", [$id, $code]);
    }
    $this->case = $this->case('GMS-2019-001801', CTT_OFFICE_A);
    DB::update("UPDATE cases.cases SET description = ?, description_language = 'har' WHERE id = ?", [CTT_DESCRIPTION, $this->case]);
    $this->officer = cttStaff('Officer Tr', 'case_officer', CTT_OFFICE_A);
    $this->translator = cttTranslator('Translator Har Tr', 'har');
});

it('asks for a translation, shows the text alone in the queue, and keeps the translation beside the original', function () {
    $request = cttRequest($this->officer);

    $queue = cttQueue($this->translator);
    expect(array_map(fn (array $q): array => array_diff_key($q, ['requested_at' => true]), $queue))->toBe([
        ['request_id' => $request, 'source_language' => 'har', 'target_locale' => 'am', 'body' => CTT_DESCRIPTION, 'source_kind' => 'case_description'],
    ]);

    $translation = cttSubmit($this->translator, $request, "  \n".CTT_TEXT."\n ");

    expect(cttQueue($this->translator))->toBe([])
        ->and(DB::scalar('SELECT description FROM cases.cases WHERE id = ?', [$this->case]))->toBe(CTT_DESCRIPTION)
        ->and(array_map(fn (array $t): array => array_diff_key($t, ['requested_at' => true, 'done_at' => true]), cttList($this->officer)))->toBe([[
            'request_id' => $request, 'source_kind' => 'case_description', 'source_id' => $this->case, 'source_language' => 'har',
            'target_locale' => 'am', 'translation_id' => $translation, 'text' => CTT_TEXT, 'translated_by' => $this->translator->id,
        ]])
        ->and(DB::scalar('SELECT method FROM cases.case_text_translations WHERE id = ?', [$translation]))->toBe('human')
        ->and(DB::scalar('SELECT done_at IS NOT NULL FROM cases.translation_requests WHERE id = ?', [$request]))->toBeTrue();

    $events = DB::select(
        "SELECT action, actor_ref, actor_role, case_id, subject, data, source_ip::text AS ip FROM audit.events
         WHERE action LIKE 'translation.%' ORDER BY id"
    );
    expect(array_map(fn (object $e): array => (array) $e, $events))->toBe([
        ['action' => 'translation.requested', 'actor_ref' => $this->officer->id, 'actor_role' => 'case_officer', 'case_id' => $this->case,
            'subject' => 'cases.translation_requests:'.$request, 'data' => '{"to": "am", "from": "har"}', 'ip' => '192.0.2.50/32'],
        ['action' => 'translation.submitted', 'actor_ref' => $this->translator->id, 'actor_role' => 'translator', 'case_id' => $this->case,
            'subject' => 'cases.case_text_translations:'.$translation, 'data' => '{"to": "am", "from": "har"}', 'ip' => '192.0.2.51/32'],
    ]);
});

it('translates a citizen message, but no staff message', function () {
    $citizen = cttMessage('Synthetic Afaan Oromoo placeholder: any news?', 'om');
    $staff = cttMessage('Synthetic: we are looking into it.', 'en', 'staff');
    $omTranslator = cttTranslator('Translator Om Tr', 'om');

    $request = cttRequest($this->officer, 'en', 'message', $citizen);
    expect(array_column(cttQueue($omTranslator), 'body'))->toBe(['Synthetic Afaan Oromoo placeholder: any news?'])
        ->and(cttQueue($this->translator))->toBe([])
        ->and(fn () => cttRequest($this->officer, 'am', 'message', $staff))->toThrow(CaseNotFound::class);

    cttSubmit($omTranslator, $request);
    expect(DB::scalar('SELECT count(*) FROM cases.case_text_translations'))->toBe(1);
});

it('finds no text of another case, or of an unknown kind', function () {
    $other = $this->case('GMS-2019-001802', CTT_OFFICE_A);
    DB::update("UPDATE cases.cases SET description = 'Synthetic: other.', description_language = 'om' WHERE id = ?", [$other]);
    $message = cttMessage('Synthetic: a message on the other case.', 'om', case: $other);

    expect(fn () => cttRequest($this->officer, 'en', 'case_description', $other))->toThrow(CaseNotFound::class)
        ->and(fn () => cttRequest($this->officer, 'en', 'message', $message))->toThrow(CaseNotFound::class)
        ->and(fn () => cttRequest($this->officer, 'en', 'evidence'))->toThrow(CaseNotFound::class)
        ->and(fn () => cttRequest($this->officer, 'en', 'case_description', cttMessage('Synthetic: a message on this case.', 'om')))->toThrow(CaseNotFound::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.translation_requests'))->toBe(0);
});

it('refuses a text of unknown language, the same language, or a target outside the four', function () {
    DB::update("UPDATE cases.cases SET description_language = 'und' WHERE id = ?", [$this->case]);
    expect(fn () => cttRequest($this->officer))->toThrow(TransitionNotAllowed::class);

    DB::update("UPDATE cases.cases SET description_language = 'har' WHERE id = ?", [$this->case]);
    expect(fn () => cttRequest($this->officer, 'har'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cttRequest($this->officer, 'fr'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => cttRequest($this->officer, 'und'))->toThrow(InvalidArgumentException::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.translation_requests'))->toBe(0);

    foreach (['om', 'am', 'en'] as $target) {
        cttRequest($this->officer, $target);
    }
    expect(DB::scalar('SELECT count(*) FROM cases.translation_requests'))->toBe(3);
});

it('asks for each text and language once', function () {
    $request = cttRequest($this->officer);
    expect(fn () => cttRequest($this->officer))->toThrow(TransitionNotAllowed::class);

    cttSubmit($this->translator, $request);
    expect(fn () => cttRequest($this->officer))->toThrow(TransitionNotAllowed::class)
        ->and(cttRequest($this->officer, 'en'))->not->toBe($request);
});

it('lets only the staff who handle cases ask, on cases they can see', function () {
    $elsewhere = cttStaff('Officer B Tr', 'case_officer', CTT_OFFICE_B);
    $excluded = cttStaff('Supervisor Excluded Tr', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);
    $dpo = cttStaff('Dpo Tr', 'dpo');

    $seeing = cttTranslator('Translator Dpo Tr', 'am');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'dpo', 'region', ?, ?)",
        [$seeing->id, $this->granter, $this->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$seeing->id]);

    expect(fn () => cttRequest($dpo))->toThrow(TransitionRefused::class)
        ->and(fn () => cttRequest($seeing))->toThrow(TransitionRefused::class)
        ->and(fn () => cttRequest($this->translator))->toThrow(CaseNotFound::class)
        ->and(fn () => cttRequest($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => cttRequest($excluded))->toThrow(CaseNotFound::class);

    $targets = ['triage_officer' => 'om', 'appellate_officer' => 'en'];
    foreach ($targets as $role => $target) {
        $request = cttRequest(cttStaff("Staff {$role}", $role), $target);
        expect(DB::scalar('SELECT requested_role FROM cases.translation_requests WHERE id = ?', [$request]))->toBe($role);
    }

    cttRequest($this->officer);
    expect(fn () => cttList($elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => cttList($excluded))->toThrow(CaseNotFound::class)
        ->and(cttList($this->officer))->toHaveCount(3);
});

it('shows a request only to translators of the text\'s language who are not excluded', function () {
    $request = cttRequest($this->officer);
    $amTranslator = cttTranslator('Translator Am Tr', 'am');
    $reviewer = cttTranslator('Reviewer Har Tr', 'har', 'language_reviewer');
    $excluded = cttTranslator('Translator Har Excluded Tr', 'har');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    expect(cttQueue($amTranslator))->toBe([])
        ->and(cttQueue($reviewer))->toBe([])
        ->and(cttQueue($excluded))->toBe([])
        ->and(cttQueue($this->officer))->toBe([])
        ->and(fn () => cttSubmit($amTranslator, $request))->toThrow(CaseNotFound::class)
        ->and(fn () => cttSubmit($reviewer, $request))->toThrow(CaseNotFound::class)
        ->and(fn () => cttSubmit($excluded, $request))->toThrow(CaseNotFound::class)
        ->and(fn () => cttSubmit($this->officer, $request))->toThrow(CaseNotFound::class)
        ->and(fn () => cttSubmit($this->translator, '00000000-0000-7000-8000-000000000999'))->toThrow(CaseNotFound::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.case_text_translations'))->toBe(0);

    // the translator never sees the case itself
    expect($this->visibleTo($this->translator->id))->toBe([]);
});

it('lists the queue oldest first', function () {
    $first = cttRequest($this->officer, 'am');
    $second = cttRequest($this->officer, 'en');

    expect(array_column(cttQueue($this->translator), 'request_id'))->toBe([$first, $second]);
});

it('takes a translation once, of 1 to 20000 characters', function () {
    $request = cttRequest($this->officer);

    foreach ([" \t\n", str_repeat('a', 20001)] as $text) {
        expect(fn () => cttSubmit($this->translator, $request, $text))->toThrow(InvalidArgumentException::class);
    }
    expect(DB::scalar('SELECT count(*) FROM cases.case_text_translations'))->toBe(0);

    cttSubmit($this->translator, $request, str_repeat('ሀ', 20000));
    expect(fn () => cttSubmit($this->translator, $request))->toThrow(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT char_length(text) FROM cases.case_text_translations'))->toBe(20000);

    $short = cttRequest($this->officer, 'en');
    cttSubmit($this->translator, $short, ' x ');
    expect(DB::scalar("SELECT t.text FROM cases.case_text_translations t JOIN cases.translation_requests r ON r.id = t.request_id WHERE r.target_locale = 'en'"))->toBe('x');
});

it('never changes or deletes a request or a translation, but closes a request once', function () {
    $request = cttRequest($this->officer);
    $translation = cttSubmit($this->translator, $request);

    expect(cttState("UPDATE cases.case_text_translations SET text = 'Synthetic: changed.' WHERE id = ?", [$translation]))->toBe('55000')
        ->and(cttState('UPDATE cases.case_text_translations SET text = NULL WHERE id = ?', [$translation]))->toBe('55000')
        ->and(cttState('UPDATE cases.case_text_translations SET translated_by = ? WHERE id = ?', [$this->officer->id, $translation]))->toBe('55000')
        ->and(cttState('UPDATE cases.case_text_translations SET created_at = now() WHERE id = ?', [$translation]))->toBe('55000')
        ->and(cttState('UPDATE cases.case_text_translations SET id = gen_random_uuid() WHERE id = ?', [$translation]))->toBe('55000')
        ->and(cttState('DELETE FROM cases.case_text_translations WHERE id = ?', [$translation]))->toBe('55000')
        ->and(cttState('UPDATE cases.translation_requests SET done_at = clock_timestamp() WHERE id = ?', [$request]))->toBe('55000')
        ->and(cttState('UPDATE cases.translation_requests SET done_at = NULL WHERE id = ?', [$request]))->toBe('55000')
        ->and(cttState('DELETE FROM cases.translation_requests WHERE id = ?', [$request]))->toBe('55000');

    $open = cttRequest($this->officer, 'en');
    expect(cttState("UPDATE cases.translation_requests SET target_locale = 'om' WHERE id = ?", [$open]))->toBe('55000')
        ->and(cttState('UPDATE cases.translation_requests SET done_at = NULL WHERE id = ?', [$open]))->toBe('55000')
        ->and(cttState('UPDATE cases.translation_requests SET requested_by = ?, done_at = clock_timestamp() WHERE id = ?', [$this->translator->id, $open]))->toBe('55000')
        ->and(cttState("UPDATE cases.translation_requests SET source_language = 'om', done_at = clock_timestamp() WHERE id = ?", [$open]))->toBe('55000')
        ->and(cttState('UPDATE cases.translation_requests SET requested_at = now() - interval \'1 day\', done_at = clock_timestamp() WHERE id = ?', [$open]))->toBe('55000')
        ->and(cttState("UPDATE cases.translation_requests SET requested_role = 'supervisor', done_at = clock_timestamp() WHERE id = ?", [$open]))->toBe('55000')
        ->and(cttState('UPDATE cases.translation_requests SET id = gen_random_uuid(), done_at = clock_timestamp() WHERE id = ?', [$open]))->toBe('55000')
        ->and(cttState('UPDATE cases.translation_requests SET case_id = ?, done_at = clock_timestamp() WHERE id = ?', [$this->case('GMS-2019-001804', CTT_OFFICE_A), $open]))->toBe('55000')
        ->and(cttState("UPDATE cases.translation_requests SET source_kind = 'message', done_at = clock_timestamp() WHERE id = ?", [$open]))->toBe('55000')
        ->and(cttState('UPDATE cases.translation_requests SET source_id = gen_random_uuid(), done_at = clock_timestamp() WHERE id = ?', [$open]))->toBe('55000')
        ->and(cttState('UPDATE cases.translation_requests SET case_id = case_id, done_at = clock_timestamp() WHERE id = ?', [$open]))->toBe('');
});

it('keeps requests and translations whole in the tables themselves', function () {
    $insert = "INSERT INTO cases.translation_requests (case_id, source_kind, source_id, source_language, target_locale, requested_by, requested_role) VALUES (?, ?, ?, ?, ?, ?, 'case_officer')";
    $other = $this->case('GMS-2019-001803', CTT_OFFICE_A);
    $request = cttRequest($this->officer);
    $translation = 'INSERT INTO cases.case_text_translations (request_id, case_id, text, method, translated_by) VALUES (?, ?, ?, ?, ?)';

    expect(cttState($insert, [$this->case, 'case_description', $this->case, 'har', 'har', $this->officer->id]))->toBe('23514')
        ->and(cttState($insert, [$this->case, 'case_description', $other, 'har', 'om', $this->officer->id]))->toBe('23514')
        ->and(cttState($insert, [$this->case, 'case_description', $this->case, 'und', 'om', $this->officer->id]))->toBe('23514')
        ->and(cttState($insert, [$this->case, 'evidence', $this->case, 'har', 'om', $this->officer->id]))->toBe('23514')
        ->and(cttState($insert, [$this->case, 'case_description', $this->case, 'har', 'am', $this->officer->id]))->toBe('23505')
        ->and(cttState($insert, [$this->case, 'case_description', $this->case, 'har', 'om', $this->officer->id]))->toBe('')
        ->and(cttState($translation, [$request, $this->case, CTT_TEXT, 'machine', $this->translator->id]))->toBe('23514')
        ->and(cttState($translation, [$request, $this->case, ' ', 'human', $this->translator->id]))->toBe('23514')
        ->and(cttState($translation, [$request, $this->case, CTT_TEXT, 'human', $this->translator->id]))->toBe('')
        ->and(cttState("UPDATE cases.translation_requests SET done_at = requested_at - interval '1 second' WHERE id = ?", [$request]))->toBe('23514');
});

it('clears the translations when the case is tombstoned, and drops its open requests from the queue', function () {
    $done = cttRequest($this->officer);
    cttSubmit($this->translator, $done);
    $open = cttRequest($this->officer, 'en');
    cttTombstone($this->case);

    expect(DB::select('SELECT text, translated_by FROM cases.case_text_translations'))
        ->toEqual([(object) ['text' => null, 'translated_by' => $this->translator->id]])
        ->and(cttQueue($this->translator))->toBe([])
        ->and(fn () => cttSubmit($this->translator, $open))->toThrow(CaseNotFound::class)
        ->and(fn () => cttRequest($this->officer, 'om'))->toThrow(CaseNotFound::class);
});

it('keeps translations from every role but the case staff, and from the citizen functions', function () {
    cttSubmit($this->translator, cttRequest($this->officer));
    $elsewhere = cttStaff('Officer B2 Tr', 'case_officer', CTT_OFFICE_B);
    $count = fn (StaffUser $user, string $table): int => test()->asRole('gms_staff', $user->id, fn () => (int) DB::scalar("SELECT count(*) FROM cases.{$table}"));

    foreach (['translation_requests', 'case_text_translations'] as $table) {
        expect($count($this->officer, $table))->toBe(1)
            ->and($count($elsewhere, $table))->toBe(0)
            ->and($count($this->translator, $table))->toBe(0)
            ->and(DB::scalar("SELECT relforcerowsecurity FROM pg_class WHERE oid = 'cases.{$table}'::regclass"))->toBeTrue()
            ->and(array_map(fn (object $r): string => $r->grantee.':'.$r->privilege_type, DB::select(
                "SELECT grantee, privilege_type FROM information_schema.role_table_grants
                 WHERE table_schema = 'cases' AND table_name = ? AND grantee <> 'gms_owner' ORDER BY grantee, privilege_type",
                [$table],
            )))->toBe(['gms_staff:SELECT']);
        foreach (['gms_citizen', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
            expect(cttState("SELECT * FROM cases.{$table}", role: $role))->toBe('42501');
        }
    }

    foreach (['gms_citizen', 'gms_worker', 'gms_report', 'gms_audit'] as $role) {
        expect(cttState("SELECT cases.request_translation(?::uuid, 'case_description', ?::uuid, 'en', NULL)", [$this->case, $this->case], $role))->toBe('42501')
            ->and(cttState('SELECT * FROM cases.translation_queue()', role: $role))->toBe('42501')
            ->and(cttState("SELECT cases.submit_translation(gen_random_uuid(), 'x', NULL)", role: $role))->toBe('42501');
    }

    expect(cttState("SELECT * FROM cases.citizen_text(?::uuid, 'case_description', ?::uuid)", [$this->case, $this->case], 'gms_staff'))->toBe('42501')
        ->and(DB::scalar(
            "SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname = 'citizen' AND (p.prosrc LIKE '%text_translations%' OR p.prosrc LIKE '%translation_requests%')"
        ))->toBe(0);
});
