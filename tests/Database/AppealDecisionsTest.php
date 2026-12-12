<?php

use App\Actions\Cases\ClaimAppeal;
use App\Actions\Cases\DecideAppeal;
use App\Actions\Cases\ReassignAppeal;
use App\Actions\Cases\TransitionCase;
use App\Domain\Cases\AppealDecision;
use App\Domain\Cases\CaseAction;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Recording the appeal decision and its reasons (issue #176; Q60).
| Synthetic staff and cases only. The case's lead office is A; the
| appellate officers have a regional scope, outside it.
*/

const AD_OFFICE_A = '00000000-0000-7000-8000-0000000009a1';
const AD_OFFICE_B = '00000000-0000-7000-8000-0000000009b1';
const AD_REASONS = 'Synthetic: the office acted on the record, and the remedy was carried out.';

/** A staff member with one role, scoped to one office or to the region (null). */
function adStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** A case of office A in $state; under appeal, with an appeal claimed by $claimant (or by nobody). */
function adCase(string $reference, string $state = 'appeal', ?StaffUser $claimant = null): string
{
    $id = test()->case($reference, AD_OFFICE_A);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    if ($state === 'appeal') {
        DB::insert("INSERT INTO cases.appeals (case_id, grounds_code, appellate_officer_id) VALUES (?, 'unfair', ?)", [$id, $claimant?->id]);
    }

    return $id;
}

function adAppeal(string $caseId): object
{
    return DB::selectOne(
        'SELECT appellate_officer_id, decision, decision_reasons, decision_language, decided_at IS NOT NULL AS decided FROM cases.appeals WHERE case_id = ?',
        [$caseId],
    );
}

function adCase2(string $caseId): object
{
    return DB::selectOne('SELECT state, closure_reason, lead_office_id FROM cases.cases WHERE id = ?', [$caseId]);
}

function adDismiss(StaffUser $user, string $caseId, ?string $reasons = AD_REASONS, ?string $language = 'en'): string
{
    test()->stepUp($user->id, 'case.dismiss_appeal', $caseId);

    return (new DecideAppeal)->handle($user, $caseId, AppealDecision::Dismissed, 'decision_stands', $reasons, $language);
}

/** The SQLSTATE of $fn, or null when it runs. */
function adState(Closure $fn): ?string
{
    try {
        DB::transaction($fn);
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return null;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ad');
    $this->approver = $this->staff('Approver Ad');
    $this->appellate = adStaff('Appellate Ad', 'appellate_officer');
    $this->appellate2 = adStaff('Appellate Two Ad', 'appellate_officer');
    $this->head = adStaff('Grievance Head Ad', 'grievance_office_head');
    $this->case = adCase('GMS-2019-001101', claimant: $this->appellate);
});

it('dismisses an appeal with written reasons, closes the case and records the decision (T18)', function () {
    expect($this->asRole('gms_staff', null, fn () => adDismiss($this->appellate, $this->case)))->toBe('T18')
        ->and(adAppeal($this->case)->decided)->toBeFalse();

    $this->stepUp($this->appellate->id, 'case.dismiss_appeal', $this->case);
    $code = (new DecideAppeal)->handle($this->appellate, $this->case, AppealDecision::Dismissed, 'decision_stands', "  \n".AD_REASONS."\t ", 'am', sourceIp: '10.20.0.5');

    expect($code)->toBe('T18')
        ->and(adCase2($this->case))->state->toBe('closed')->closure_reason->toBe('appeal_dismissed')->lead_office_id->toBe(AD_OFFICE_A)
        ->and(adAppeal($this->case))
        ->appellate_officer_id->toBe($this->appellate->id)
        ->decision->toBe('dismissed')
        ->decision_reasons->toBe(AD_REASONS)
        ->decision_language->toBe('am')
        ->decided->toBeTrue();

    $event = DB::selectOne(
        "SELECT actor_ref, actor_role, subject, data::text AS data, host(source_ip) AS ip FROM audit.events WHERE case_id = ? AND action = 'appeal.decided'",
        [$this->case],
    );
    expect($event)
        ->actor_ref->toBe($this->appellate->id)
        ->actor_role->toBe('appellate_officer')
        ->subject->toStartWith('cases.appeals:')
        ->ip->toBe('10.20.0.5')
        ->and(json_decode($event->data, true))->toEqualCanonicalizing(['decision' => 'dismissed', 'reason_code' => 'decision_stands', 'written_reasons' => true])
        ->and($event->data)->not->toContain('Synthetic')
        ->and(DB::selectOne("SELECT data->>'reason_code' AS reason, host(source_ip) AS ip FROM audit.events WHERE case_id = ? AND action = 'case.state_changed'", [$this->case]))
        ->reason->toBe('decision_stands')->ip->toBe('10.20.0.5');
});

it('upholds an appeal and sends the case to its new lead office (T17), with or without written reasons', function () {
    $other = adCase('GMS-2019-001102', claimant: $this->appellate);
    $this->stepUp($this->appellate->id, 'case.uphold_appeal', $this->case);
    $this->stepUp($this->appellate->id, 'case.uphold_appeal', $other);

    expect((new DecideAppeal)->handle($this->appellate, $this->case, AppealDecision::Upheld, 'new_facts', null, 'en', AD_OFFICE_B))->toBe('T17')
        ->and(adCase2($this->case))->state->toBe('assigned')->closure_reason->toBeNull()->lead_office_id->toBe(AD_OFFICE_B)
        ->and(adAppeal($this->case))->decision->toBe('upheld')->decision_reasons->toBeNull()->decision_language->toBeNull()->decided->toBeTrue()
        ->and(json_decode((string) DB::scalar("SELECT data::text FROM audit.events WHERE case_id = ? AND action = 'appeal.decided'", [$this->case]), true))
        ->toEqualCanonicalizing(['decision' => 'upheld', 'reason_code' => 'new_facts', 'written_reasons' => false]);

    expect((new DecideAppeal)->handle($this->appellate, $other, AppealDecision::Upheld, 'new_facts', AD_REASONS, 'om', AD_OFFICE_A))->toBe('T17')
        ->and(adCase2($other))->state->toBe('assigned')->lead_office_id->toBe(AD_OFFICE_A)
        ->and(adAppeal($other))->decision->toBe('upheld')->decision_reasons->toBe(AD_REASONS)->decision_language->toBe('om');
});

it('refuses a decision without what it needs, and leaves the appeal undecided', function () {
    $refusals = [
        'no reasons' => fn () => adDismiss($this->appellate, $this->case, null),
        'blank reasons' => fn () => adDismiss($this->appellate, $this->case, " \t\r\n "),
        'no language' => fn () => adDismiss($this->appellate, $this->case, AD_REASONS, null),
        'unknown language' => fn () => adDismiss($this->appellate, $this->case, AD_REASONS, 'und'),
        'too long' => fn () => adDismiss($this->appellate, $this->case, str_repeat('x', 5001)),
        'no language for uphold reasons' => fn () => (new DecideAppeal)->handle($this->appellate, $this->case, AppealDecision::Upheld, 'new_facts', AD_REASONS, null, AD_OFFICE_B),
        'no office' => fn () => (new DecideAppeal)->handle($this->appellate, $this->case, AppealDecision::Upheld, 'new_facts'),
        'bad reason code' => fn () => (new DecideAppeal)->handle($this->appellate, $this->case, AppealDecision::Dismissed, 'Decision Stands', AD_REASONS, 'en'),
    ];

    foreach ($refusals as $name => $refusal) {
        expect($refusal)->toThrow(InvalidArgumentException::class, null, $name);
    }

    expect(adCase2($this->case)->state)->toBe('appeal')
        ->and(adAppeal($this->case))->decision->toBeNull()->decision_reasons->toBeNull()->decided->toBeFalse()
        ->and(adDismiss($this->appellate, $this->case, str_repeat('y', 5000)))->toBe('T18');
});

it('refuses an unknown decision in the database', function () {
    expect(adState(fn () => $this->asRole('gms_staff', $this->appellate->id, fn () => DB::scalar(
        "SELECT cases.decide_appeal(?::uuid, 'quashed', 'new_facts', 'Synthetic reasons.', 'en', ?::uuid, NULL)",
        [$this->case, AD_OFFICE_B],
    ))))->toBe('22023')
        ->and(adState(fn () => $this->asRole('gms_staff', $this->appellate->id, fn () => DB::scalar(
            "SELECT cases.decide_appeal(?::uuid, NULL, 'new_facts', 'Synthetic reasons.', 'en', ?::uuid, NULL)",
            [$this->case, AD_OFFICE_B],
        ))))->toBe('22023');
});

it('lets only the officer who claimed the appeal decide it, while it is under review', function () {
    $unclaimed = adCase('GMS-2019-001103');
    $investigation = adCase('GMS-2019-001104', 'investigation');
    $excluded = adStaff('Appellate Hidden Ad', 'appellate_officer');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded->id]);

    expect(fn () => adDismiss($this->appellate2, $this->case))->toThrow(TransitionRefused::class)
        ->and(fn () => adDismiss($this->appellate, $unclaimed))->toThrow(TransitionRefused::class)
        ->and(fn () => adDismiss($this->appellate, $investigation))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => adDismiss($excluded, $this->case))->toThrow(CaseNotFound::class)
        ->and(adAppeal($this->case)->decided)->toBeFalse()
        ->and(adAppeal($unclaimed)->decided)->toBeFalse();

    (new ClaimAppeal)->handle($this->appellate2, $unclaimed);
    expect(adDismiss($this->appellate2, $unclaimed))->toBe('T18');
});

it('keeps the rules of apply_transition on top: outside the lead office, not the approver', function () {
    // the claimant later took a post in the lead office
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$this->appellate->id, AD_OFFICE_A]);

    expect(fn () => adDismiss($this->appellate, $this->case))->toThrow(TransitionRefused::class)
        ->and(adAppeal($this->case)->decided)->toBeFalse();
});

it('sends T17 and T18 to DecideAppeal, even for the claimant', function () {
    expect(fn () => (new TransitionCase)->handle($this->appellate, $this->case, CaseAction::DismissAppeal, 'appellate_officer', 'decision_stands'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new TransitionCase)->handle($this->appellate, $this->case, CaseAction::UpholdAppeal, 'appellate_officer', 'new_facts', null, AD_OFFICE_B))
        ->toThrow(InvalidArgumentException::class)
        ->and(adCase2($this->case)->state)->toBe('appeal');
});

it('never changes a decision once recorded, but lets the tombstone clear its reasons', function () {
    adDismiss($this->appellate, $this->case);

    expect(fn () => adDismiss($this->appellate, $this->case))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => (new ReassignAppeal)->handle($this->head, $this->case, $this->appellate2))->toThrow(TransitionNotAllowed::class);

    $changes = [
        'decision' => "decision = 'upheld'",
        'time' => 'decided_at = decided_at - interval \'1 day\'',
        'officer' => 'appellate_officer_id = '.DB::getPdo()->quote($this->appellate2->id).'::uuid',
        'language' => "decision_language = 'om'",
        'reasons' => "decision_reasons = 'Synthetic: other reasons.'",
        'undecided' => 'decision = NULL, decided_at = NULL',
    ];
    foreach ($changes as $name => $set) {
        expect(adState(fn () => DB::update("UPDATE cases.appeals SET {$set} WHERE case_id = ?", [$this->case])))->toBe('55000', $name);
    }

    // the statement of the retention job (2026_12_10_001900)
    expect(adState(fn () => DB::update(
        'UPDATE cases.appeals SET grounds = NULL, grounds_language = NULL, decision_reasons = NULL WHERE case_id = ?', [$this->case],
    )))->toBeNull()
        ->and(adAppeal($this->case))->decision->toBe('dismissed')->decision_reasons->toBeNull()->decision_language->toBe('en')->decided->toBeTrue();
});

it('keeps a decision whole in the table', function () {
    $other = adCase('GMS-2019-001105');
    $n = 10;
    $insert = function (string $columns, string $values) use (&$n): ?string {
        $case = test()->case('GMS-2019-0011'.$n++, AD_OFFICE_A);

        return adState(fn () => DB::insert("INSERT INTO cases.appeals (case_id, grounds_code, {$columns}) VALUES (?, 'unfair', {$values})", [$case]));
    };

    expect($insert('decision', "'dismissed'"))->toBe('23514')
        ->and($insert('decided_at', 'now()'))->toBe('23514')
        ->and($insert('decision, decided_at', "'dismissed', now()"))->toBe('23514')
        ->and($insert('decision_reasons, decision_language', "'Synthetic reasons.', 'en'"))->toBe('23514')
        ->and($insert('decision_language', "'en'"))->toBe('23514')
        ->and($insert('decision, decided_at, appellate_officer_id, decision_reasons', "'dismissed', now(), '{$this->appellate->id}', 'Synthetic reasons.'"))->toBe('23514')
        ->and($insert('decision, decided_at, appellate_officer_id, decision_reasons, decision_language', "'dismissed', now(), '{$this->appellate->id}', '', 'en'"))->toBe('23514')
        ->and($insert('decision, decided_at, appellate_officer_id, decision_language', "'dismissed', now(), '{$this->appellate->id}', 'und'"))->toBe('23514')
        ->and($insert('decision, decided_at, appellate_officer_id, decision_reasons, decision_language', "'dismissed', now(), '{$this->appellate->id}', 'Synthetic reasons.', 'en'"))->toBeNull()
        ->and(adAppeal($other)->decided)->toBeFalse();
});

it('keeps staff and other roles from writing a decision directly', function () {
    expect($this->isDenied(fn () => $this->asRole('gms_staff', $this->appellate->id, fn () => DB::update(
        "UPDATE cases.appeals SET decision = 'dismissed', decided_at = now() WHERE case_id = ?", [$this->case],
    ))))->toBeTrue()
        ->and($this->isDenied(fn () => $this->asRole('gms_worker', null, fn () => DB::scalar(
            "SELECT cases.decide_appeal(?::uuid, 'dismissed', 'decision_stands', 'Synthetic reasons.', 'en', NULL, NULL)", [$this->case],
        ))))->toBeTrue()
        ->and(adAppeal($this->case)->decided)->toBeFalse();
});
