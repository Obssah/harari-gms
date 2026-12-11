<?php

use App\Actions\Cases\CloseEarly;
use App\Actions\Cases\TransitionCase;
use App\Actions\Citizen\ViewCase;
use App\Actions\Intake\OpenReceipt;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\ClosureReason;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Models\StaffUser;
use App\Ports\KeyManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Closing a case early, with the referral or what the citizen is told
| (T4; issue #270; domain-model.md T4; Q101). Synthetic staff, cases,
| referrals and texts only; the Amharic texts are placeholders, not real
| translations.
*/

const ECL_EXPLANATION = 'Synthetic placeholder: ቅሬታዎ ከዚህ ቢሮ ሥልጣን ውጭ ነው።';

function eclStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

/** A registered case in Amharic, or in no language. */
function eclCase(string $reference, ?string $locale = 'am'): string
{
    $case = test()->case($reference, null);
    DB::update('UPDATE cases.cases SET locale = ? WHERE id = ?', [$locale, $case]);

    return $case;
}

function eclClose(?string $case = null, ClosureReason $closure = ClosureReason::Redirected, ?string $referral = 'R-ECL1', ?string $explanation = null, string $reason = 'outside_mandate', ?string $ip = null, ?StaffUser $user = null): string
{
    $user ??= test()->triage;

    return app(CloseEarly::class)->handle($user, $case ?? test()->case, 'triage_officer', $closure, $reason, $referral, $explanation, $ip);
}

/** What $callback throws, or null. */
function eclThrown(Closure $callback): ?Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function eclState(string $sql, array $bindings = []): string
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

/** Fires the deferred check now; returns its SQLSTATE, or '' when it passes. */
function eclCommitCheck(): string
{
    try {
        DB::statement('SET CONSTRAINTS cases.cases_closed_early_say_why IMMEDIATE');
        DB::statement('SET CONSTRAINTS cases.cases_closed_early_say_why DEFERRED');

        return '';
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }
}

/** A receipt holding the case, and a proof for it. */
function eclProof(string $caseId): string
{
    $code = ReceiptCode::generate();
    $receipt = (string) DB::scalar(
        'INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES (?, ?) RETURNING id',
        [app(KeyManager::class)->hmac('receipt-pepper', $code->normalised()), ReceiptPin::hash('492107')],
    );
    DB::insert('INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (?, ?)', [$receipt, $caseId]);

    return app(OpenReceipt::class)->handle($code->display(), '492107')->proofs[$caseId];
}

/** @return array<string, mixed>|null the early closure in the filer's view, in $locale */
function eclShown(string $case, string $locale = 'am'): ?array
{
    $proof = eclProof($case);

    return test()->asRole('gms_citizen', null, fn () => app(ViewCase::class)->handle($case, $proof, $locale))['early_closure'];
}

/** @return array<string, mixed> */
function eclRow(string $case): array
{
    return (array) DB::selectOne(
        'SELECT closure_reason, reason_code, referral_destination_id, citizen_explanation, explanation_locale, closed_by,
                closed_at = (SELECT c.closed_at FROM cases.cases c WHERE c.id = e.case_id) AS at_closure
         FROM cases.early_closures e WHERE case_id = ?',
        [$case],
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ecl');
    $this->approver = $this->staff('Approver Ecl');
    $this->triage = eclStaff('Triage Ecl', 'triage_officer');
    $this->officer = eclStaff('Officer Ecl', 'case_officer');
    $this->referral = (string) DB::scalar(
        "INSERT INTO directory.referral_destinations (code, kind, name, contact, hours) VALUES ('R-ECL1', 'ombudsman', 'Synthetic ombudsman', 'Synthetic: call 0000', 'Synthetic: weekdays') RETURNING id",
    );
    DB::insert("INSERT INTO directory.referral_destinations (code, kind, name, contact, active) VALUES ('R-ECL2', 'court', 'Synthetic court', 'Synthetic: the court desk', false)");
    $this->case = eclCase('HR-2026-ECL01');
});

it('closes a case as redirected to an active referral, keeps why and audits it', function () {
    $id = eclClose(ip: '192.0.2.30');

    expect(DB::selectOne('SELECT state, closure_reason FROM cases.cases WHERE id = ?', [$this->case]))
        ->toEqual((object) ['state' => 'closed', 'closure_reason' => 'redirected'])
        ->and(eclRow($this->case))->toBe([
            'closure_reason' => 'redirected', 'reason_code' => 'outside_mandate', 'referral_destination_id' => $this->referral,
            'citizen_explanation' => null, 'explanation_locale' => null, 'closed_by' => $this->triage->id, 'at_closure' => true,
        ])
        ->and(array_map(fn (object $r): array => [$r->actor_kind, $r->actor_ref, $r->actor_role, $r->action, $r->case_id, $r->subject, json_decode($r->data, true), $r->ip], DB::select(
            "SELECT actor_kind, actor_ref, actor_role, action, case_id, subject, data, host(source_ip) AS ip FROM audit.events WHERE action = 'case.closed_early' ORDER BY id",
        )))->toBe([
            ['staff', $this->triage->id, 'triage_officer', 'case.closed_early', $this->case, "cases.early_closures:{$id}",
                ['referral' => 'R-ECL1', 'explained' => false, 'reason_code' => 'outside_mandate', 'closure_reason' => 'redirected'], '192.0.2.30'],
        ])
        ->and(DB::scalar("SELECT data->>'reason_code' FROM audit.events WHERE action = 'case.state_changed' AND case_id = ? ORDER BY id DESC LIMIT 1", [$this->case]))
        ->toBe('outside_mandate')
        ->and(eclCommitCheck())->toBe('');
});

it('keeps an explanation with a redirection, in the case language, and from triage too', function () {
    app(TransitionCase::class)->handle($this->triage, $this->case, CaseAction::StartTriage, 'triage_officer');
    eclClose(explanation: "  \n".ECL_EXPLANATION."\t ");

    expect(eclRow($this->case))->toMatchArray([
        'closure_reason' => 'redirected', 'referral_destination_id' => $this->referral,
        'citizen_explanation' => ECL_EXPLANATION, 'explanation_locale' => 'am',
    ])
        ->and(DB::scalar("SELECT data->>'explained' FROM audit.events WHERE action = 'case.closed_early'"))->toBe('true')
        ->and(eclCommitCheck())->toBe('');
});

it('closes a case as not accepted, saying why to the citizen, with no referral', function () {
    eclClose(closure: ClosureReason::NotAccepted, referral: null, explanation: ' '.ECL_EXPLANATION, reason: 'not_a_grievance');

    expect(eclRow($this->case))->toBe([
        'closure_reason' => 'not_accepted', 'reason_code' => 'not_a_grievance', 'referral_destination_id' => null,
        'citizen_explanation' => ECL_EXPLANATION, 'explanation_locale' => 'am', 'closed_by' => $this->triage->id, 'at_closure' => true,
    ])
        ->and(json_decode((string) DB::scalar("SELECT data FROM audit.events WHERE action = 'case.closed_early'"), true))
        ->toBe(['referral' => null, 'explained' => true, 'reason_code' => 'not_a_grievance', 'closure_reason' => 'not_accepted'])
        ->and(eclCommitCheck())->toBe('');
});

it('refuses an early closure that does not say why, and leaves the case as it was', function (Closure $call, string $exception) {
    expect(eclThrown(fn () => $call($this->case)))->toBeInstanceOf($exception)
        ->and(DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->case]))->toBe('registered')
        ->and(DB::scalar('SELECT count(*) FROM cases.early_closures'))->toBe(0)
        ->and(DB::scalar("SELECT count(*) FROM audit.events WHERE action IN ('case.closed_early', 'case.state_changed')"))->toBe(0);
})->with([
    'redirected with no referral' => [fn (string $case) => eclClose($case, referral: null), InvalidArgumentException::class],
    'redirected to an unknown referral' => [fn (string $case) => eclClose($case, referral: 'R-NONE'), InvalidArgumentException::class],
    'redirected to an inactive referral' => [fn (string $case) => eclClose($case, referral: 'R-ECL2'), InvalidArgumentException::class],
    'not accepted with a referral' => [fn (string $case) => eclClose($case, ClosureReason::NotAccepted, explanation: ECL_EXPLANATION), InvalidArgumentException::class],
    'not accepted with no explanation' => [fn (string $case) => eclClose($case, ClosureReason::NotAccepted, referral: null), InvalidArgumentException::class],
    'not accepted with a blank explanation' => [fn (string $case) => eclClose($case, ClosureReason::NotAccepted, referral: null, explanation: " \t\n "), InvalidArgumentException::class],
    'an explanation of 4001 characters' => [fn (string $case) => eclClose($case, ClosureReason::NotAccepted, referral: null, explanation: str_repeat('a', 4001)), InvalidArgumentException::class],
    'a reason code that is not a code' => [fn (string $case) => eclClose($case, reason: 'Outside mandate'), InvalidArgumentException::class],
    'withdrawn, which is not an early closure' => [fn (string $case) => eclClose($case, ClosureReason::Withdrawn), InvalidArgumentException::class],
    'an explanation on a case with no language' => [function (string $case) {
        DB::update('UPDATE cases.cases SET locale = NULL WHERE id = ?', [$case]);
        eclClose($case, ClosureReason::NotAccepted, referral: null, explanation: ECL_EXPLANATION);
    }, TransitionNotAllowed::class],
]);

it('takes an explanation of 4000 characters', function () {
    eclClose(closure: ClosureReason::NotAccepted, referral: null, explanation: str_repeat('a', 4000));

    expect(mb_strlen((string) DB::scalar('SELECT citizen_explanation FROM cases.early_closures')))->toBe(4000);
});

it('refuses the database call with the reason the state machine gives', function () {
    $call = fn (string $closure, ?string $referral, ?string $explanation): string => eclState(
        'SELECT cases.close_early(?::uuid, ?, ?, ?, ?, ?, NULL)',
        [$this->case, 'triage_officer', $closure, 'outside_mandate', $referral, $explanation],
    );
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$this->triage->id]);

    expect($call('withdrawn', null, ECL_EXPLANATION))->toBe('22023')
        ->and($call('redirected', null, null))->toBe('22023')
        ->and($call('not_accepted', 'R-ECL1', ECL_EXPLANATION))->toBe('22023')
        ->and($call('not_accepted', null, '   '))->toBe('22023')
        ->and($call('not_accepted', null, str_repeat('b', 4001)))->toBe('22023')
        ->and($call('not_accepted', null, ECL_EXPLANATION))->toBe('');
});

it('lets only a triage officer who can see the case close it early, and only from registered or triage', function () {
    expect(eclThrown(fn () => eclClose(user: $this->officer)))->toBeInstanceOf(TransitionRefused::class);

    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->triage->id]);
    expect(eclThrown(fn () => eclClose()))->toBeInstanceOf(CaseNotFound::class);

    $routed = eclCase('HR-2026-ECL02');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'assigned' WHERE id = ?", [$routed]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    expect(eclThrown(fn () => eclClose($routed)))->toBeInstanceOf(TransitionNotAllowed::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.early_closures'))->toBe(0);
});

it('refuses at commit a case closed early without saying why', function () {
    app(TransitionCase::class)->handle($this->triage, $this->case, CaseAction::CloseEarly, 'triage_officer', 'outside_mandate', ClosureReason::NotAccepted);

    expect(eclCommitCheck())->toBe('23514');
});

it('commits an early closure that says why, and the other changes of state', function () {
    eclClose(eclCase('HR-2026-ECL03'));
    app(TransitionCase::class)->handle($this->triage, eclCase('HR-2026-ECL04'), CaseAction::StartTriage, 'triage_officer');
    app(TransitionCase::class)->handle($this->triage, $this->case, CaseAction::CloseEarly, 'triage_officer', 'outside_mandate', ClosureReason::NotAccepted);
    DB::insert(
        'INSERT INTO cases.early_closures (case_id, closure_reason, reason_code, citizen_explanation, explanation_locale, closed_by, closed_at)
         SELECT id, closure_reason, ?, ?, ?, ?, closed_at FROM cases.cases WHERE id = ?',
        ['outside_mandate', ECL_EXPLANATION, 'am', $this->triage->id, $this->case],
    );

    expect(eclCommitCheck())->toBe('');
});

it('checks the closure it was written for, not an older one', function () {
    $older = (string) DB::scalar('SELECT now() - interval \'1 day\'');
    DB::insert(
        "INSERT INTO cases.early_closures (case_id, closure_reason, reason_code, citizen_explanation, explanation_locale, closed_by, closed_at)
         VALUES (?, 'not_accepted', 'outside_mandate', ?, 'am', ?, ?)",
        [$this->case, ECL_EXPLANATION, $this->triage->id, $older],
    );
    app(TransitionCase::class)->handle($this->triage, $this->case, CaseAction::CloseEarly, 'triage_officer', 'outside_mandate', ClosureReason::NotAccepted);

    expect(eclCommitCheck())->toBe('23514');
});

it('keeps each early closure whole', function () {
    eclClose(closure: ClosureReason::NotAccepted, referral: null, explanation: ECL_EXPLANATION);
    $closedAt = (string) DB::scalar('SELECT closed_at FROM cases.cases WHERE id = ?', [$this->case]);
    $insert = fn (string $columns, string $values, ?string $case = null): string => eclState(
        "INSERT INTO cases.early_closures (case_id, closed_by, closed_at, {$columns}) VALUES (?, ?, ?, {$values})",
        [$case ?? $this->case, $this->triage->id, $case === null ? '2026-01-01 00:00:00+03' : $closedAt],
    );

    expect($insert('closure_reason, reason_code', "'redirected', 'outside_mandate'"))->toBe('23514')
        ->and($insert('closure_reason, reason_code, referral_destination_id', "'not_accepted', 'outside_mandate', '{$this->referral}'"))->toBe('23514')
        ->and($insert('closure_reason, reason_code', "'withdrawn', 'outside_mandate'"))->toBe('23514')
        ->and($insert('closure_reason, reason_code', "'not_accepted', 'Outside'"))->toBe('23514')
        ->and($insert('closure_reason, reason_code', "'not_accepted', '".str_repeat('a', 65)."'"))->toBe('23514')
        ->and($insert('closure_reason, reason_code, citizen_explanation', "'not_accepted', 'outside_mandate', 'Why.'"))->toBe('23514')
        ->and($insert('closure_reason, reason_code, explanation_locale', "'not_accepted', 'outside_mandate', 'am'"))->toBe('23514')
        ->and($insert('closure_reason, reason_code, citizen_explanation, explanation_locale', "'not_accepted', 'outside_mandate', ' ', 'am'"))->toBe('23514')
        ->and($insert('closure_reason, reason_code, citizen_explanation, explanation_locale', "'not_accepted', 'outside_mandate', 'Why.', 'so'"))->toBe('23514')
        ->and($insert('closure_reason, reason_code', "'not_accepted', 'outside_mandate'", $this->case))->toBe('23505')
        ->and($insert('closure_reason, reason_code, referral_destination_id', "'redirected', '".str_repeat('a', 64)."', '{$this->referral}'"))->toBe('')
        ->and(eclState("UPDATE cases.early_closures SET reason_code = 'other' WHERE case_id = ?", [$this->case]))->toBe('55000')
        ->and(eclState('UPDATE cases.early_closures SET citizen_explanation = NULL, explanation_locale = NULL WHERE case_id = ?', [$this->case]))->toBe('55000')
        ->and(eclState("UPDATE cases.early_closures SET citizen_explanation = 'Changed.' WHERE case_id = ?", [$this->case]))->toBe('55000');
});

it('clears the explanation when the case is tombstoned, and keeps the code and the referral', function () {
    $kept = eclCase('HR-2026-ECL05');
    eclClose($kept, ClosureReason::NotAccepted, referral: null, explanation: ECL_EXPLANATION);
    eclClose(explanation: ECL_EXPLANATION);
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$this->case]);

    expect(eclRow($this->case))->toMatchArray([
        'closure_reason' => 'redirected', 'reason_code' => 'outside_mandate', 'referral_destination_id' => $this->referral,
        'citizen_explanation' => null, 'explanation_locale' => null,
    ])
        ->and(eclState("UPDATE cases.early_closures SET citizen_explanation = 'Back.', explanation_locale = 'am' WHERE case_id = ?", [$this->case]))->toBe('55000')
        ->and(eclState("UPDATE cases.early_closures SET reason_code = 'other', citizen_explanation = NULL WHERE case_id = ?", [$this->case]))->toBe('55000')
        ->and(eclState("UPDATE cases.early_closures SET referral_destination_id = NULL, closure_reason = 'not_accepted' WHERE case_id = ?", [$this->case]))->toBe('55000')
        ->and(eclState("UPDATE cases.early_closures SET referral_destination_id = (SELECT id FROM directory.referral_destinations WHERE code = 'R-ECL2') WHERE case_id = ?", [$this->case]))->toBe('55000')
        ->and(eclState('UPDATE cases.early_closures SET closed_by = ? WHERE case_id = ?', [$this->officer->id, $this->case]))->toBe('55000')
        ->and(eclRow($kept)['citizen_explanation'])->toBe(ECL_EXPLANATION);
});

it('shows the filer why, with the referral in their language, while the case stays closed early', function () {
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.referral_destinations', ?, 'name', 'am', 'Synthetic placeholder: እንባ ጠባቂ', 'Synthetic ombudsman', 'approved', ?, ?, now()),
                ('directory.referral_destinations', ?, 'hours', 'am', 'Synthetic placeholder: ከሰኞ እስከ ዓርብ', 'Synthetic: weekdays', 'approved', ?, ?, now())",
        [$this->referral, $this->granter, $this->approver, $this->referral, $this->granter, $this->approver],
    );
    expect(eclShown($this->case))->toBeNull();
    eclClose(explanation: ECL_EXPLANATION);

    $referral = [
        'code' => 'R-ECL1', 'kind' => 'ombudsman', 'name' => 'Synthetic placeholder: እንባ ጠባቂ', 'name_lang' => 'am',
        'contact' => 'Synthetic: call 0000', 'hours' => 'Synthetic placeholder: ከሰኞ እስከ ዓርብ', 'hours_lang' => 'am',
    ];
    expect(eclShown($this->case))->toBe(['reason_code' => 'outside_mandate', 'explanation' => ECL_EXPLANATION, 'language' => 'am', 'referral' => $referral])
        ->and(eclShown($this->case, 'en')['referral'])->toBe(array_merge($referral, [
            'name' => 'Synthetic ombudsman', 'name_lang' => 'en', 'hours' => 'Synthetic: weekdays', 'hours_lang' => 'en',
        ]))
        ->and(eclShown($this->case, 'xx')['referral']['name'])->toBe('Synthetic ombudsman');

    // A deactivated referral is still the one the case was sent to.
    DB::update("UPDATE directory.referral_destinations SET active = false WHERE code = 'R-ECL1'");
    expect(eclShown($this->case)['referral']['code'] ?? null)->toBe('R-ECL1');

    // Once appealed, the appeal is what the filer follows.
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'appeal', closure_reason = NULL, closed_at = NULL WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    expect(eclShown($this->case))->toBeNull();
});

it('shows a case not accepted without a referral, and nothing on a case closed otherwise', function () {
    // An earlier closure of the same case, since appealed and reopened, is not this one.
    DB::insert(
        "INSERT INTO cases.early_closures (case_id, closure_reason, reason_code, referral_destination_id, closed_by, closed_at)
         VALUES (?, 'redirected', 'earlier_code', ?, ?, now() - interval '40 days')",
        [$this->case, $this->referral, $this->triage->id],
    );
    eclClose(closure: ClosureReason::NotAccepted, referral: null, explanation: ECL_EXPLANATION, reason: 'not_a_grievance');
    expect(eclShown($this->case))->toBe(['reason_code' => 'not_a_grievance', 'explanation' => ECL_EXPLANATION, 'language' => 'am', 'referral' => null]);

    $withdrawn = eclCase('HR-2026-ECL06');
    DB::insert(
        "INSERT INTO cases.early_closures (case_id, closure_reason, reason_code, citizen_explanation, explanation_locale, closed_by, closed_at)
         VALUES (?, 'not_accepted', 'outside_mandate', ?, 'am', ?, '2026-12-01 10:00:00+03')",
        [$withdrawn, ECL_EXPLANATION, $this->triage->id],
    );
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'withdrawn', closed_at = '2026-12-01 10:00:00+03' WHERE id = ?", [$withdrawn]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect(eclShown($withdrawn))->toBeNull();
});

it('shows the early closures to the staff who can see the case, and to nobody else', function () {
    eclClose(explanation: ECL_EXPLANATION);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->officer->id]);

    expect(test()->asRole('gms_staff', $this->triage->id, fn () => DB::scalar('SELECT count(*) FROM cases.early_closures')))->toBe(1)
        ->and(test()->asRole('gms_staff', $this->officer->id, fn () => DB::scalar('SELECT count(*) FROM cases.early_closures')))->toBe(0);

    $roles = "('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')";
    expect(array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r WHERE r.rolname IN {$roles} AND has_function_privilege(r.rolname, 'cases.close_early(uuid, text, text, text, text, text, inet)', 'EXECUTE') ORDER BY r.rolname",
    ), 'rolname'))->toBe(['gms_staff']);
    foreach (['INSERT', 'UPDATE', 'DELETE'] as $right) {
        expect(DB::scalar("SELECT has_table_privilege('gms_staff', 'cases.early_closures', ?)", [$right]))->toBeFalse();
    }
    expect(DB::scalar("SELECT has_table_privilege('gms_citizen', 'cases.early_closures', 'SELECT')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('gms_staff', 'cases.require_early_closure()', 'EXECUTE')"))->toBeFalse();
});

it('answers the early closure on /api/v1, the referral in the language asked for', function () {
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.referral_destinations', ?, 'name', 'am', 'Synthetic placeholder: እንባ ጠባቂ', 'Synthetic ombudsman', 'approved', ?, ?, now())",
        [$this->referral, $this->granter, $this->approver],
    );
    eclClose(explanation: ECL_EXPLANATION);
    $proof = eclProof($this->case);
    $get = fn (string $language) => test()->asRole('gms_citizen', null, fn () => test()->getJson(
        "/api/v1/cases/{$this->case}",
        ['Authorization' => "Bearer {$proof}", 'Accept-Language' => $language],
    )->assertOk()->json('early_closure'));

    expect($get('am'))->toBe([
        'reason_code' => 'outside_mandate', 'explanation' => ECL_EXPLANATION, 'language' => 'am',
        'referral' => [
            'code' => 'R-ECL1', 'kind' => 'ombudsman', 'name' => 'Synthetic placeholder: እንባ ጠባቂ', 'name_lang' => 'am',
            'contact' => 'Synthetic: call 0000', 'hours' => 'Synthetic: weekdays', 'hours_lang' => 'en',
        ],
    ])
        ->and($get('en')['referral']['name'])->toBe('Synthetic ombudsman');
});
