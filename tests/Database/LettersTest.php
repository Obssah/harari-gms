<?php

use App\Actions\Cases\CloseEarly;
use App\Actions\Intake\OpenReceipt;
use App\Domain\Cases\ClosureReason;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Models\StaffUser;
use App\Ports\KeyManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Letters, part a: queued at each decision, composed by the worker,
| frozen with a hash and a verification code (C15, E04; issue #272;
| Q102). Synthetic staff, cases, referrals and texts only; the Amharic
| texts are placeholders, not real translations.
*/

const LTR_REASON = 'Synthetic: the citizen asked for the letter in English.';
const LTR_EXPLANATION = 'Synthetic placeholder: ቅሬታዎ ወደ ሌላ ተቋም ተልኳል።';

function ltrStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$id, $role, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

/** A case in Amharic, in $state. */
function ltrCase(string $reference, string $state = 'registered'): string
{
    $case = test()->case($reference, null);
    DB::update("UPDATE cases.cases SET locale = 'am' WHERE id = ?", [$case]);
    if ($state !== 'registered') {
        ltrForce($case, $state);
    }

    return $case;
}

/** Moves the case to $state, as a transition would, at $at. */
function ltrForce(string $case, string $state, ?string $closure = null, string $at = 'clock_timestamp()'): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = ?, closure_reason = ?, closed_at = CASE WHEN ? = 'closed' THEN {$at} END, state_changed_at = {$at} WHERE id = ?",
        [$state, $closure, $state, $case],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** @return list<array{kind: string, status: string, at_change: bool}> */
function ltrQueued(string $case): array
{
    return array_map(fn (object $r): array => (array) $r, DB::select(
        'SELECT kind, status, occasion_at = (SELECT c.state_changed_at FROM cases.cases c WHERE c.id = l.case_id) AS at_change
         FROM cases.letters l WHERE case_id = ? ORDER BY occasion_at, id',
        [$case],
    ));
}

/** @return list<object> as the worker claims them */
function ltrClaim(int $limit = 10): array
{
    return test()->asRole('gms_worker', null, fn () => DB::select('SELECT * FROM cases.claim_letters(?)', [$limit]));
}

/** Claims the case's letter for the worker, outside a rolled-back role, and returns its id. */
function ltrComposing(string $case): string
{
    return (string) DB::scalar(
        "UPDATE cases.letters SET status = 'composing', claimed_at = now() WHERE case_id = ? AND status = 'due' RETURNING id",
        [$case],
    );
}

/** @param array<string, mixed> $content */
function ltrIssue(string $letter, array $content, string $locale = 'am'): string
{
    return (string) DB::scalar('SELECT cases.issue_letter(?::uuid, ?, ?::jsonb)', [$letter, $locale, json_encode($content)]);
}

/** @return array<string, mixed> */
function ltrContent(string $case, string $kind): array
{
    return [
        'reference' => DB::scalar('SELECT reference FROM cases.cases WHERE id = ?', [$case]),
        'kind' => $kind,
        'body' => 'Synthetic placeholder: የውሳኔ ደብዳቤ።',
    ];
}

/** The SQLSTATE of a statement, run in its own savepoint; '' when it passes. */
function ltrState(string $sql, array $bindings = []): string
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

/** A receipt holding the case, and a proof for it. */
function ltrProof(string $caseId): string
{
    $code = ReceiptCode::generate();
    $receipt = (string) DB::scalar(
        'INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES (?, ?) RETURNING id',
        [app(KeyManager::class)->hmac('receipt-pepper', $code->normalised()), ReceiptPin::hash('492107')],
    );
    DB::insert('INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (?, ?)', [$receipt, $caseId]);

    return app(OpenReceipt::class)->handle($code->display(), '492107')->proofs[$caseId];
}

/** An issued letter of a case closed as no_response (T20); returns [letter, code]. */
function ltrIssued(string $reference): array
{
    $case = ltrCase($reference, 'awaiting_citizen');
    ltrForce($case, 'closed', 'no_response');
    $letter = ltrComposing($case);

    return [$letter, ltrIssue($letter, ltrContent($case, 't20'))];
}

/** As a supervisor with a fresh step-up for the letter's case: the SQLSTATE of a reissue, or the new letter's id. */
function ltrReissue(StaffUser $user, string $letter, string $reason = LTR_REASON, bool $stepUp = true): string
{
    return test()->asRole('gms_staff', $user->id, function () use ($letter, $reason, $stepUp) {
        if ($stepUp) {
            DB::select('SELECT access.record_step_up(?, (SELECT case_id FROM cases.letters WHERE id = ?))', ['case.reissue_letter', $letter]);
        }
        try {
            return (string) DB::scalar("SELECT cases.reissue_letter(?::uuid, ?, '192.0.2.40'::inet)", [$letter, $reason]);
        } catch (QueryException $e) {
            return 'error:'.$e->getCode();
        }
    });
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ltr');
    $this->approver = $this->staff('Approver Ltr');
    $this->triage = ltrStaff('Triage Ltr', 'triage_officer');
    $this->supervisor = ltrStaff('Supervisor Ltr', 'supervisor');
});

it('queues a letter for each decision the citizen is told of, and for nothing else', function (string $from, string $to, ?string $closure, ?string $kind) {
    $case = ltrCase('HR-2026-LTR01', $from);
    $before = count(ltrQueued($case));
    ltrForce($case, $to, $closure);

    expect(array_slice(ltrQueued($case), $before))->toBe($kind === null ? [] : [['kind' => $kind, 'status' => 'due', 'at_change' => true]]);
})->with([
    'T4 redirected' => ['registered', 'closed', 'redirected', 't4'],
    'T4 not accepted' => ['triage', 'closed', 'not_accepted', 't4'],
    'T12 decision made' => ['pending_approval', 'resolved', null, 't12'],
    'T17 appeal upheld' => ['appeal', 'assigned', null, 't17'],
    'T18 appeal dismissed' => ['appeal', 'closed', 'appeal_dismissed', 't18'],
    'T20 no response' => ['awaiting_citizen', 'closed', 'no_response', 't20'],
    'T2 triage' => ['registered', 'triage', null, null],
    'T3 routed' => ['triage', 'assigned', null, null],
    'T15 closed after the resolution' => ['resolved', 'closed', 'resolved', null],
    'T19 withdrawn' => ['investigation', 'closed', 'withdrawn', null],
    'T14 appeal' => ['resolved', 'appeal', null, null],
]);

it('queues nothing when the state does not change', function () {
    $case = ltrCase('HR-2026-LTR02', 'resolved');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'resolved', state_changed_at = clock_timestamp() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect(array_column(ltrQueued($case), 'kind'))->toBe(['t12']);
});

it('gives the worker the due letters, oldest first, and takes back a claim left for 15 minutes', function () {
    // Queued newest case first, but the older letters go out first.
    $cases = [ltrCase('HR-2026-LTR03'), ltrCase('HR-2026-LTR04'), ltrCase('HR-2026-LTR05')];
    foreach (array_reverse($cases, true) as $i => $case) {
        DB::insert("INSERT INTO cases.letters (case_id, kind, occasion_at, created_at) VALUES (?, 't4', now(), now() - make_interval(mins => ?))", [$case, 10 - $i]);
    }

    $first = test()->asRole('gms_worker', null, fn () => [
        DB::select('SELECT case_id, kind, reissue_of FROM cases.claim_letters(2)'),
        DB::select('SELECT case_id FROM cases.claim_letters(2)'),
        DB::select('SELECT case_id FROM cases.claim_letters(2)'),
    ]);
    expect($first[0])->toEqual([
        (object) ['case_id' => $cases[0], 'kind' => 't4', 'reissue_of' => null],
        (object) ['case_id' => $cases[1], 'kind' => 't4', 'reissue_of' => null],
    ])
        ->and(array_column($first[1], 'case_id'))->toBe([$cases[2]])
        ->and($first[2])->toBe([]);

    DB::update("UPDATE cases.letters SET status = 'composing', claimed_at = now() - interval '14 minutes' WHERE case_id = ?", [$cases[0]]);
    DB::update("UPDATE cases.letters SET status = 'composing', claimed_at = now() - interval '16 minutes' WHERE case_id = ?", [$cases[1]]);
    expect(array_column(ltrClaim(), 'case_id'))->toBe([$cases[1], $cases[2]]);
});

it('claims 1 to 100 letters', function (?int $limit, string $state) {
    expect(test()->asRole('gms_worker', null, fn () => ltrState('SELECT * FROM cases.claim_letters(?)', [$limit])))->toBe($state);
})->with([[0, '22023'], [101, '22023'], [null, '22023'], [1, ''], [100, '']]);

it('gives the worker the facts of a T4 letter, with the referral in the case language', function () {
    $referral = (string) DB::scalar("INSERT INTO directory.referral_destinations (code, kind, name, contact, hours) VALUES ('R-LTR1', 'ombudsman', 'Synthetic ombudsman', 'Synthetic: call 0000', 'Synthetic: weekdays') RETURNING id");
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.referral_destinations', ?, 'name', 'am', 'Synthetic placeholder: እንባ ጠባቂ', 'Synthetic ombudsman', 'approved', ?, ?, now()),
                ('directory.referral_destinations', ?, 'hours', 'am', 'Synthetic placeholder: ከሰኞ እስከ ዓርብ', 'Synthetic: weekdays', 'approved', ?, ?, now())",
        [$referral, $this->granter, $this->approver, $referral, $this->granter, $this->approver],
    );
    $case = ltrCase('HR-2026-LTR06');
    // An earlier closing of the same case says nothing in this letter.
    DB::insert(
        "INSERT INTO cases.early_closures (case_id, closure_reason, reason_code, citizen_explanation, explanation_locale, closed_by, closed_at)
         VALUES (?, 'not_accepted', 'earlier_code', 'Synthetic: an earlier closing.', 'am', ?, now() - interval '40 days')",
        [$case, $this->triage->id],
    );
    app(CloseEarly::class)->handle($this->triage, $case, 'triage_officer', ClosureReason::Redirected, 'outside_mandate', 'R-LTR1', LTR_EXPLANATION);
    $letter = ltrComposing($case);
    $day = (string) DB::scalar('SELECT sla.local_day(closed_at)::text FROM cases.cases WHERE id = ?', [$case]);
    $appealBy = (string) DB::scalar('SELECT sla.local_day(c.closed_at + cases.appeal_window(c))::text FROM cases.cases c WHERE id = ?', [$case]);

    $facts = fn (string $locales) => json_decode((string) test()->asRole('gms_worker', null, fn () => DB::scalar('SELECT cases.letter_facts(?::uuid, ?::text[])', [$letter, $locales])), true);
    expect($facts('{am}'))->toBe([
        'kind' => 't4', 'dated' => $day, 'locale' => 'am', 'referral' => [
            'code' => 'R-LTR1', 'kind' => 'ombudsman', 'name' => 'Synthetic placeholder: እንባ ጠባቂ', 'hours' => 'Synthetic placeholder: ከሰኞ እስከ ዓርብ', 'contact' => 'Synthetic: call 0000',
        ],
        'appeal_by' => $appealBy, 'reference' => 'HR-2026-LTR06', 'explanation' => LTR_EXPLANATION, 'reason_code' => 'outside_mandate', 'closure_reason' => 'redirected',
    ])
        ->and($facts('{}')['referral']['name'])->toBe('Synthetic ombudsman')
        ->and($facts('{}')['referral']['hours'])->toBe('Synthetic: weekdays');
});

it('gives the worker the facts of the other letters, and only while composing', function () {
    $proposer = ltrStaff('Officer Ltr', 'case_officer');
    $grant = (string) DB::scalar(
        "INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at) VALUES (?, 'case.approve_resolution', now(), now() + interval '5 minutes') RETURNING id",
        [$this->supervisor->id],
    );

    $resolved = ltrCase('HR-2026-LTR07', 'pending_approval');
    DB::insert(
        "INSERT INTO cases.resolution_proposals (case_id, outcome_code, proposed_by, decision, decided_by, decided_at, step_up_grant_id, citizen_explanation, explanation_locale, corrective_action, root_cause_code)
         VALUES (?, 'remedied', ?, 'approved', ?, now() - interval '2 hours', ?, ?, 'am', 'Synthetic: the permit is issued.', 'late_service'),
                (?, 'not_upheld', ?, 'returned', ?, now() - interval '1 hour', NULL, NULL, NULL, NULL, NULL)",
        [$resolved, $proposer->id, $this->supervisor->id, $grant, LTR_EXPLANATION, $resolved, $proposer->id, $this->supervisor->id],
    );
    ltrForce($resolved, 'resolved');
    $upheld = ltrCase('HR-2026-LTR08', 'appeal');
    DB::insert(
        "INSERT INTO cases.appeals (case_id, grounds_code, appellate_officer_id, decision, decision_reasons, decision_language, decided_at) VALUES (?, 'unfair', ?, 'upheld', 'Synthetic: the facts were not weighed.', 'en', now())",
        [$upheld, $this->supervisor->id],
    );
    ltrForce($upheld, 'assigned');
    $silent = ltrCase('HR-2026-LTR09', 'awaiting_citizen');
    ltrForce($silent, 'closed', 'no_response', "now() - interval '3 days'");
    $due = ltrCase('HR-2026-LTR10', 'awaiting_citizen');
    ltrForce($due, 'closed', 'no_response');

    $letters = array_map(fn (string $case): string => ltrComposing($case), [$resolved, $upheld, $silent]);
    $dueLetter = (string) DB::scalar('SELECT id FROM cases.letters WHERE case_id = ?', [$due]);
    $facts = test()->asRole('gms_worker', null, fn () => array_map(
        fn (string $letter): array => json_decode((string) DB::scalar('SELECT cases.letter_facts(?::uuid)', [$letter]), true),
        $letters,
    ));
    $day = fn (string $case): string => (string) DB::scalar('SELECT sla.local_day(state_changed_at)::text FROM cases.cases WHERE id = ?', [$case]);
    $rateBy = (string) DB::scalar('SELECT sla.local_day(c.state_changed_at + cases.rating_window(c))::text FROM cases.cases c WHERE id = ?', [$resolved]);

    expect($facts[0])->toBe([
        'kind' => 't12', 'dated' => $day($resolved), 'locale' => 'am', 'outcome' => 'remedied', 'rate_by' => $rateBy,
        'reference' => 'HR-2026-LTR07', 'explanation' => LTR_EXPLANATION, 'corrective_action' => 'Synthetic: the permit is issued.',
    ])
        ->and($facts[1])->toBe([
            'kind' => 't17', 'dated' => $day($upheld), 'locale' => 'am', 'reasons' => 'Synthetic: the facts were not weighed.',
            'decision' => 'upheld', 'reference' => 'HR-2026-LTR08', 'reasons_language' => 'en',
        ])
        ->and($facts[2])->toBe(['kind' => 't20', 'dated' => $day($silent), 'locale' => 'am', 'reference' => 'HR-2026-LTR09'])
        ->and(test()->asRole('gms_worker', null, fn () => ltrState('SELECT cases.letter_facts(?::uuid)', [$dueLetter])))->toBe('55000');
});

it('writes English as the language of a case that has none', function () {
    $case = ltrCase('HR-2026-LTR11', 'awaiting_citizen');
    DB::update('UPDATE cases.cases SET locale = NULL WHERE id = ?', [$case]);
    ltrForce($case, 'closed', 'no_response');
    $letter = ltrComposing($case);

    expect(json_decode((string) DB::scalar('SELECT cases.letter_facts(?::uuid)', [$letter]), true)['locale'])->toBe('en')
        ->and(ltrState('SELECT cases.issue_letter(?::uuid, ?, ?::jsonb)', [$letter, 'am', json_encode(ltrContent($case, 't20'))]))->toBe('22023')
        ->and(ltrIssue($letter, ltrContent($case, 't20'), 'en'))->toMatch('/^[0-9A-F]{20}$/');
});

it('issues a letter once, frozen, with the hash of its content and a verification code', function () {
    $case = ltrCase('HR-2026-LTR12', 'awaiting_citizen');
    ltrForce($case, 'closed', 'no_response');
    $letter = ltrComposing($case);
    $content = ltrContent($case, 't20');

    expect(ltrState('SELECT cases.issue_letter(?::uuid, ?, ?::jsonb)', [$letter, 'am', json_encode(['kind' => 't20', 'reference' => 'HR-2026-OTHER'])]))->toBe('22023')
        ->and(ltrState('SELECT cases.issue_letter(?::uuid, ?, ?::jsonb)', [$letter, 'am', json_encode(['kind' => 't12'] + $content)]))->toBe('22023')
        ->and(ltrState('SELECT cases.issue_letter(?::uuid, ?, ?::jsonb)', [$letter, 'am', '[1]']))->toBe('22023')
        ->and(ltrState('SELECT cases.issue_letter(?::uuid, ?, NULL)', [$letter, 'am']))->toBe('22023')
        ->and(ltrState('SELECT cases.issue_letter(?::uuid, ?, ?::jsonb)', [$letter, 'om', json_encode($content)]))->toBe('22023')
        ->and(ltrState('SELECT cases.issue_letter(?::uuid, NULL, ?::jsonb)', [$letter, json_encode($content)]))->toBe('22023');

    $code = ltrIssue($letter, $content);
    $row = DB::selectOne('SELECT status, claimed_at, locale, content::text AS content, content_sha256, verify_code, issued_at IS NOT NULL AS issued FROM cases.letters WHERE id = ?', [$letter]);
    expect($code)->toMatch('/^[0-9A-F]{20}$/')
        ->and($row->status)->toBe('issued')
        ->and($row->claimed_at)->toBeNull()
        ->and($row->locale)->toBe('am')
        ->and(json_decode($row->content, true))->toEqual($content)
        ->and($row->content_sha256)->toBe(hash('sha256', $row->content))
        ->and($row->verify_code)->toBe($code)
        ->and($row->issued)->toBeTrue()
        ->and(ltrState('SELECT cases.issue_letter(?::uuid, ?, ?::jsonb)', [$letter, 'am', json_encode($content)]))->toBe('55000');

    $audit = DB::selectOne("SELECT actor_kind, actor_ref, actor_role, case_id, subject, data, source_ip FROM audit.events WHERE action = 'case.letter_issued'");
    expect([$audit->actor_kind, $audit->actor_ref, $audit->actor_role, $audit->case_id, $audit->subject, $audit->source_ip])
        ->toBe(['system', null, null, $case, "cases.letters:{$letter}", null])
        ->and(json_decode($audit->data, true))->toBe(['kind' => 't20', 'locale' => 'am', 'sha256' => $row->content_sha256, 'reissue_of' => null]);

    // Codes are not reused, and a letter not being composed is not issued.
    [, $other] = ltrIssued('HR-2026-LTR13');
    $waiting = ltrCase('HR-2026-LTR14', 'awaiting_citizen');
    ltrForce($waiting, 'closed', 'no_response');
    expect($other)->not->toBe($code)
        ->and(ltrState('SELECT cases.issue_letter(id, ?, ?::jsonb) FROM cases.letters WHERE case_id = ?', ['am', json_encode(ltrContent($waiting, 't20')), $waiting]))->toBe('55000')
        ->and(ltrState("SELECT cases.issue_letter('00000000-0000-0000-0000-000000000000'::uuid, 'am', '{}'::jsonb)"))->toBe('55000');
});

it('keeps each letter whole', function () {
    [$letter] = ltrIssued('HR-2026-LTR15');
    $case = (string) DB::scalar('SELECT case_id FROM cases.letters WHERE id = ?', [$letter]);
    $due = ltrCase('HR-2026-LTR16', 'awaiting_citizen');
    ltrForce($due, 'closed', 'no_response');
    $insert = fn (string $columns, string $values): string => ltrState(
        "INSERT INTO cases.letters (case_id, occasion_at, {$columns}) VALUES (?, now() - interval '3 days', {$values})", [$case],
    );
    $hash = str_repeat('a', 64);

    expect($insert('kind', "'t5'"))->toBe('23514')
        ->and($insert('kind, status', "'t20', 'composing'"))->toBe('23514')
        ->and($insert('kind, claimed_at', "'t20', now()"))->toBe('23514')
        ->and($insert('kind, status, issued_at, locale, content, content_sha256', "'t20', 'issued', now(), 'am', '{}', '{$hash}'"))->toBe('23514')
        ->and($insert('kind, status, issued_at, locale, content, verify_code', "'t20', 'issued', now(), 'am', '{}', 'ABCDEF0123456789ABCD'"))->toBe('23514')
        ->and($insert('kind, status, issued_at, content, content_sha256, verify_code', "'t20', 'issued', now(), '{}', '{$hash}', 'ABCDEF0123456789ABCD'"))->toBe('23514')
        ->and($insert('kind, status, locale, content, content_sha256, verify_code', "'t20', 'issued', 'am', '{}', '{$hash}', 'ABCDEF0123456789ABCD'"))->toBe('23514')
        ->and($insert('kind, status, issued_at, locale, content_sha256, verify_code', "'t20', 'issued', now(), 'am', '{$hash}', 'ABCDEF0123456789ABCD'"))->toBe('23514')
        ->and($insert('kind, content', "'t20', '{}'"))->toBe('23514')
        ->and($insert('kind, content_cleared_at', "'t20', now()"))->toBe('23514')
        ->and($insert('kind, status, issued_at, locale, content, content_sha256, verify_code', "'t20', 'issued', now(), 'so', '{}', '{$hash}', 'ABCDEF0123456789ABCD'"))->toBe('23514')
        ->and($insert('kind, status, issued_at, locale, content, content_sha256, verify_code', "'t20', 'issued', now(), 'am', '[]', '{$hash}', 'ABCDEF0123456789ABCD'"))->toBe('23514')
        ->and($insert('kind, status, issued_at, locale, content, content_sha256, verify_code', "'t20', 'issued', now(), 'am', '{}', 'abc', 'ABCDEF0123456789ABCD'"))->toBe('23514')
        ->and($insert('kind, status, issued_at, locale, content, content_sha256, verify_code', "'t20', 'issued', now(), 'am', '{}', '{$hash}', 'abcdef0123456789abcd'"))->toBe('23514')
        ->and($insert('kind, reissue_reason', "'t20', 'Synthetic: a reason.'"))->toBe('23514')
        ->and($insert('kind, reissue_of, reissue_reason', "'t20', '{$letter}', 'Synthetic: a reason.'"))->toBe('23514')
        ->and($insert('kind, reissue_of, requested_by', "'t20', '{$letter}', '{$this->supervisor->id}'"))->toBe('23514')
        ->and($insert('kind, reissue_of, reissue_reason, requested_by', "'t20', '{$letter}', 'Too short', '{$this->supervisor->id}'"))->toBe('23514')
        ->and($insert('kind, status, issued_at, locale, content, content_sha256, verify_code', "'t20', 'issued', now(), 'am', '{}', '{$hash}', 'ABCDEF0123456789ABCD'"))->toBe('')
        ->and($insert('kind, reissue_of, reissue_reason, requested_by', "'t20', '{$letter}', 'Synthetic: a reason.', '{$this->supervisor->id}'"))->toBe('')
        ->and(ltrState(
            "INSERT INTO cases.letters (case_id, occasion_at, kind, reissue_of, reissue_reason, requested_by)
             VALUES (?, now(), 't20', ?, 'Synthetic: a reason.', ?), (?, now(), 't20', ?, 'Synthetic: a second copy.', ?)",
            [$case, $letter, $this->supervisor->id, $case, $letter, $this->supervisor->id],
        ))->toBe('23505')
        ->and(ltrState(
            'INSERT INTO cases.letters (case_id, kind, occasion_at) SELECT case_id, kind, occasion_at FROM cases.letters WHERE id = ?', [$letter],
        ))->toBe('23505')
        ->and(ltrState(
            "INSERT INTO cases.letters (case_id, kind, occasion_at, status, issued_at, locale, content, content_sha256, verify_code)
             SELECT ?, 't20', now() - interval '9 days', 'issued', now(), 'am', '{}', content_sha256, verify_code FROM cases.letters WHERE id = ?", [$case, $letter],
        ))->toBe('23505');

    expect(ltrState("UPDATE cases.letters SET content = '{\"kind\": \"t20\"}' WHERE id = ?", [$letter]))->toBe('55000')
        ->and(ltrState('UPDATE cases.letters SET content = NULL, content_cleared_at = now() WHERE id = ?', [$letter]))->toBe('55000')
        ->and(ltrState("UPDATE cases.letters SET verify_code = 'ABCDEF0123456789ABCD' WHERE id = ?", [$letter]))->toBe('55000')
        ->and(ltrState('DELETE FROM cases.letters WHERE id = ?', [$letter]))->toBe('55000')
        ->and(ltrState("UPDATE cases.letters SET kind = 't12' WHERE case_id = ?", [$due]))->toBe('55000')
        ->and(ltrState('UPDATE cases.letters SET occasion_at = now() WHERE case_id = ?', [$due]))->toBe('55000')
        ->and(ltrState('UPDATE cases.letters SET case_id = ? WHERE case_id = ?', [$case, $due]))->toBe('55000')
        ->and(ltrState("UPDATE cases.letters SET status = 'composing', claimed_at = now() WHERE case_id = ?", [$due]))->toBe('');
});

it('lets a supervisor ask for the newest letter again, once, with a reason and a step-up', function () {
    [$letter, $code] = ltrIssued('HR-2026-LTR17');
    $case = (string) DB::scalar('SELECT case_id FROM cases.letters WHERE id = ?', [$letter]);
    $excluded = ltrStaff('Excluded Supervisor Ltr', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$case, $excluded->id]);

    expect(ltrReissue($this->triage, $letter))->toBe('error:42501')
        ->and(ltrReissue($excluded, $letter))->toBe('error:P0002')
        ->and(ltrReissue($this->supervisor, '00000000-0000-0000-0000-000000000000'))->toBe('error:P0002')
        ->and(ltrReissue($this->supervisor, $letter, stepUp: false))->toBe('error:42501')
        ->and(ltrReissue($this->supervisor, $letter, 'Too short'))->toBe('error:22023')
        ->and(ltrReissue($this->supervisor, $letter, '  Too short  '))->toBe('error:22023')
        ->and(ltrReissue($this->supervisor, $letter, str_repeat('a', 2001)))->toBe('error:22023');

    // For keeps (asRole rolls back): as the owner acting as the supervisor.
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$this->supervisor->id]);
    DB::select('SELECT access.record_step_up(?, ?::uuid)', ['case.reissue_letter', $case]);
    $again = (string) DB::scalar("SELECT cases.reissue_letter(?::uuid, ?, '192.0.2.40'::inet)", [$letter, '  '.LTR_REASON.' ']);
    DB::select("SELECT set_config('app.staff_id', '', true)");

    expect((array) DB::selectOne('SELECT case_id, kind, status, reissue_of, reissue_reason, requested_by, occasion_at = (SELECT occasion_at FROM cases.letters WHERE id = ?) AS same_occasion FROM cases.letters WHERE id = ?', [$letter, $again]))
        ->toBe(['case_id' => $case, 'kind' => 't20', 'status' => 'due', 'reissue_of' => $letter, 'reissue_reason' => LTR_REASON, 'requested_by' => $this->supervisor->id, 'same_occasion' => true])
        ->and((array) DB::selectOne("SELECT actor_ref, actor_role, case_id, subject, host(source_ip) AS ip FROM audit.events WHERE action = 'case.letter_reissue_requested'"))
        ->toBe(['actor_ref' => $this->supervisor->id, 'actor_role' => 'supervisor', 'case_id' => $case, 'subject' => "cases.letters:{$again}", 'ip' => '192.0.2.40'])
        ->and(json_decode((string) DB::scalar("SELECT data FROM audit.events WHERE action = 'case.letter_reissue_requested'"), true))
        ->toMatchArray(['kind' => 't20', 'reissue_of' => $letter])
        ->and(ltrReissue($this->supervisor, $letter))->toBe('error:55000')
        ->and(ltrReissue($this->supervisor, $again))->toBe('error:55000');

    // The old letter stays current until the new one is issued.
    $verify = fn (string $code) => test()->asRole('gms_citizen', null, fn () => DB::selectOne('SELECT current FROM citizen.verify_letter(?)', [$code])?->current);
    $proof = ltrProof($case);
    $current = fn () => test()->asRole('gms_citizen', null, fn () => array_column(
        DB::select('SELECT id, current FROM citizen.case_letters(?::uuid, ?)', [$case, $proof]), 'current', 'id',
    ));
    expect($verify($code))->toBeTrue()
        ->and($current())->toBe([$letter => true]);
    DB::update("UPDATE cases.letters SET status = 'composing', claimed_at = now() WHERE id = ?", [$again]);
    $newCode = ltrIssue($again, ltrContent($case, 't20'), 'en');
    expect($verify($code))->toBeFalse()
        ->and($current())->toBe([$letter => false, $again => true])
        ->and($verify($newCode))->toBeTrue()
        ->and(json_decode((string) DB::scalar("SELECT data FROM audit.events WHERE action = 'case.letter_issued' ORDER BY id DESC LIMIT 1"), true)['reissue_of'])->toBe($letter);
});

it('refuses to ask again for a letter of a tombstoned case', function () {
    [$letter] = ltrIssued('HR-2026-LTR18');
    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now()
        WHERE id = (SELECT case_id FROM cases.letters WHERE id = ?)", [$letter]);

    expect(ltrReissue($this->supervisor, $letter))->toBe('error:55000');
});

it('shows the filer their issued letters, and lets anyone check a code without the content', function () {
    [$letter, $code] = ltrIssued('HR-2026-LTR19');
    $case = (string) DB::scalar('SELECT case_id FROM cases.letters WHERE id = ?', [$letter]);
    $other = ltrCase('HR-2026-LTR20');
    $proof = ltrProof($case);
    $otherProof = ltrProof($other);
    $sha = (string) DB::scalar('SELECT content_sha256 FROM cases.letters WHERE id = ?', [$letter]);
    $day = (string) DB::scalar('SELECT sla.local_day(issued_at)::text FROM cases.letters WHERE id = ?', [$letter]);
    // A letter still due is not shown.
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'appeal', closure_reason = NULL, closed_at = NULL WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    ltrForce($case, 'closed', 'appeal_dismissed');

    $seen = test()->asRole('gms_citizen', null, function () use ($case, $proof, $other, $otherProof, $code) {
        $letters = DB::select('SELECT id, kind, locale, issued_on::text AS issued_on, verify_code, content_sha256, current, content::text AS content FROM citizen.case_letters(?::uuid, ?)', [$case, $proof]);

        return [
            $letters,
            DB::select('SELECT * FROM citizen.case_letters(?::uuid, ?)', [$other, $otherProof]),
            ltrState('SELECT * FROM citizen.case_letters(?::uuid, ?)', [$case, $otherProof]),
            array_map(fn (object $r): array => (array) $r, DB::select('SELECT issued_on::text AS issued_on, content_sha256, current FROM citizen.verify_letter(?)', [' '.strtolower($code).' '])),
            DB::select("SELECT * FROM citizen.verify_letter('ABCDEF0123456789ABCD')"),
        ];
    });

    expect(count($seen[0]))->toBe(1)
        ->and([$seen[0][0]->id, $seen[0][0]->kind, $seen[0][0]->locale, $seen[0][0]->issued_on, $seen[0][0]->verify_code, $seen[0][0]->content_sha256, $seen[0][0]->current])
        ->toBe([$letter, 't20', 'am', $day, $code, $sha, true])
        ->and(json_decode($seen[0][0]->content, true)['reference'])->toBe('HR-2026-LTR19')
        ->and($seen[1])->toBe([])
        ->and($seen[2])->toBe('P0002')
        ->and($seen[3])->toBe([['issued_on' => $day, 'content_sha256' => $sha, 'current' => true]])
        ->and($seen[4])->toBe([]);
});

it('clears the content at the tombstone, keeps the hash and the code, and cancels the letters not yet issued', function () {
    [$letter, $code] = ltrIssued('HR-2026-LTR21');
    [$kept] = ltrIssued('HR-2026-LTR22');
    $case = (string) DB::scalar('SELECT case_id FROM cases.letters WHERE id = ?', [$letter]);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'appeal', closure_reason = NULL, closed_at = NULL WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    ltrForce($case, 'assigned');
    $composing = (string) DB::scalar("SELECT id FROM cases.letters WHERE case_id = ? AND kind = 't17'", [$case]);
    DB::update("UPDATE cases.letters SET status = 'composing', claimed_at = now() WHERE id = ?", [$composing]);
    ltrForce($case, 'closed', 'no_response');
    $sha = (string) DB::scalar('SELECT content_sha256 FROM cases.letters WHERE id = ?', [$letter]);

    DB::update("UPDATE cases.cases SET filer_ref = NULL, description = NULL, description_language = NULL, incident_date = NULL,
        woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$case]);

    expect(array_map(fn (object $r): array => (array) $r, DB::select(
        'SELECT kind, status, claimed_at IS NULL AS unclaimed, content IS NULL AS cleared, content_cleared_at IS NOT NULL AS stamped, content_sha256 IS NOT NULL AS hashed
         FROM cases.letters WHERE case_id = ? ORDER BY occasion_at, id', [$case],
    )))->toBe([
        ['kind' => 't20', 'status' => 'issued', 'unclaimed' => true, 'cleared' => true, 'stamped' => true, 'hashed' => true],
        ['kind' => 't17', 'status' => 'cancelled', 'unclaimed' => true, 'cleared' => true, 'stamped' => false, 'hashed' => false],
        ['kind' => 't20', 'status' => 'cancelled', 'unclaimed' => true, 'cleared' => true, 'stamped' => false, 'hashed' => false],
    ])
        ->and(test()->asRole('gms_citizen', null, fn () => DB::selectOne('SELECT content_sha256 FROM citizen.verify_letter(?)', [$code])?->content_sha256))->toBe($sha)
        ->and(DB::scalar('SELECT content IS NOT NULL FROM cases.letters WHERE id = ?', [$kept]))->toBeTrue()
        ->and(ltrClaim())->toBe([])
        ->and(ltrState("UPDATE cases.letters SET status = 'due' WHERE id = ?", [$composing]))->toBe('55000')
        ->and(ltrState("UPDATE cases.letters SET content = '{}', content_cleared_at = NULL WHERE id = ?", [$letter]))->toBe('55000');
});

it('lets each runtime role do only its part', function () {
    [$letter] = ltrIssued('HR-2026-LTR23');
    $case = (string) DB::scalar('SELECT case_id FROM cases.letters WHERE id = ?', [$letter]);
    $excluded = ltrStaff('Excluded Ltr', 'case_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$case, $excluded->id]);
    $roles = "('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report')";
    $executors = fn (string $function): array => array_column(DB::select(
        "SELECT r.rolname FROM pg_roles r WHERE r.rolname IN {$roles} AND has_function_privilege(r.rolname, ?, 'EXECUTE') ORDER BY r.rolname", [$function],
    ), 'rolname');

    expect($executors('cases.claim_letters(integer)'))->toBe(['gms_worker'])
        ->and($executors('cases.letter_facts(uuid, text[])'))->toBe(['gms_worker'])
        ->and($executors('cases.issue_letter(uuid, text, jsonb)'))->toBe(['gms_worker'])
        ->and($executors('cases.reissue_letter(uuid, text, inet)'))->toBe(['gms_staff'])
        ->and($executors('citizen.case_letters(uuid, text)'))->toBe(['gms_citizen'])
        ->and($executors('citizen.verify_letter(text)'))->toBe(['gms_citizen'])
        ->and($executors('cases.queue_letter()'))->toBe([])
        ->and($executors('cases.letters_tombstoned()'))->toBe([])
        ->and(test()->asRole('gms_staff', $this->supervisor->id, fn () => DB::scalar('SELECT count(*) FROM cases.letters')))->toBe(1)
        ->and(test()->asRole('gms_staff', $excluded->id, fn () => DB::scalar('SELECT count(*) FROM cases.letters')))->toBe(0);
    foreach (['gms_citizen', 'gms_worker', 'gms_audit', 'gms_report'] as $role) {
        expect(DB::scalar("SELECT has_table_privilege(?, 'cases.letters', 'SELECT')", [$role]))->toBeFalse();
    }
    foreach (['INSERT', 'UPDATE', 'DELETE'] as $right) {
        expect(DB::scalar("SELECT has_table_privilege('gms_staff', 'cases.letters', ?)", [$right]))->toBeFalse()
            ->and(DB::scalar("SELECT has_table_privilege('gms_worker', 'cases.letters', ?)", [$right]))->toBeFalse();
    }
});
