<?php

use App\Actions\Cases\DecideAppeal;
use App\Actions\Citizen\ViewCase;
use App\Actions\Intake\OpenReceipt;
use App\Domain\Cases\AppealDecision;
use App\Domain\Intake\ReceiptCode;
use App\Domain\Intake\ReceiptPin;
use App\Models\StaffUser;
use App\Ports\KeyManager;
use Illuminate\Support\Facades\DB;

/*
| The citizen sees the appeal decision on the case page (issue #178;
| domain-model.md T17, T18). Synthetic staff, cases and texts only.
*/

const CAD_OFFICE_A = '00000000-0000-7000-8000-0000000009a1';
const CAD_OFFICE_B = '00000000-0000-7000-8000-0000000009b1';
const CAD_REASONS = 'Synthetic: the permit office followed the rules, and the fee was refunded.';

function cadStaff(string $name): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'appellate_officer', 'region', ?, ?)",
        [$id, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$id]);

    return StaffUser::query()->findOrFail($id);
}

/** @param array<string, string|null> $columns */
function cadForce(string $caseId, array $columns): void
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET '.implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns))).' WHERE id = ?',
        [...array_values($columns), $caseId],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
}

/** A case of office A under appeal, claimed by the appellate officer. */
function cadAppealed(string $reference): string
{
    $id = test()->case($reference, CAD_OFFICE_A);
    cadForce($id, ['state' => 'appeal']);
    DB::insert("INSERT INTO cases.appeals (case_id, grounds_code, appellate_officer_id) VALUES (?, 'unfair', ?)", [$id, test()->appellate->id]);

    return $id;
}

/** A receipt holding the case, and a proof for it. */
function cadProof(string $caseId): string
{
    $code = ReceiptCode::generate();
    $receipt = (string) DB::scalar(
        'INSERT INTO identity.receipts (lookup_hash, pin_hash) VALUES (?, ?) RETURNING id',
        [app(KeyManager::class)->hmac('receipt-pepper', $code->normalised()), ReceiptPin::hash('492107')],
    );
    DB::insert('INSERT INTO identity.receipt_cases (receipt_id, case_id) VALUES (?, ?)', [$receipt, $caseId]);

    return app(OpenReceipt::class)->handle($code->display(), '492107')->proofs[$caseId];
}

/** The citizen's view of the case, as gms_citizen. */
function cadView(string $caseId): object
{
    $proof = cadProof($caseId);

    return test()->asRole('gms_citizen', null, fn () => DB::selectOne('SELECT * FROM citizen.case_view(?::uuid, ?)', [$caseId, $proof]));
}

function cadToday(): string
{
    return (string) DB::scalar('SELECT sla.local_day(now())::text');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cad');
    $this->approver = $this->staff('Approver Cad');
    $this->appellate = cadStaff('Appellate Cad');
    $this->case = cadAppealed('GMS-2019-001201');
});

it('shows nothing while the appeal is under review', function () {
    expect(cadView($this->case))
        ->public_stage->toBe('appeal')
        ->appeal_decision->toBeNull()->appeal_reasons->toBeNull()->appeal_reasons_language->toBeNull()->appeal_decided_on->toBeNull()
        ->and((new ViewCase)->handle($this->case, cadProof($this->case))['appeal_decision'])->toBeNull();
});

it('shows a dismissal with its reasons, their language and the date', function () {
    $this->stepUp($this->appellate->id, 'case.dismiss_appeal', $this->case);
    (new DecideAppeal)->handle($this->appellate, $this->case, AppealDecision::Dismissed, 'decision_stands', CAD_REASONS, 'am');

    $view = cadView($this->case);
    expect([$view->public_stage, $view->closure_reason, $view->appeal_decision, $view->appeal_reasons, $view->appeal_reasons_language, $view->appeal_decided_on])
        ->toBe(['closed', 'appeal_dismissed', 'dismissed', CAD_REASONS, 'am', cadToday()]);

    $shown = (new ViewCase)->handle($this->case, cadProof($this->case));
    expect($shown['appeal_decision'])->toBe(['decision' => 'dismissed', 'reasons' => CAD_REASONS, 'language' => 'am', 'decided_on' => cadToday()])
        ->and(json_encode($shown))->not->toContain($this->appellate->id)->not->toContain('Appellate Cad');
});

it('shows an upheld appeal, with or without written reasons', function () {
    $other = cadAppealed('GMS-2019-001202');
    $this->stepUp($this->appellate->id, 'case.uphold_appeal', $this->case);
    (new DecideAppeal)->handle($this->appellate, $this->case, AppealDecision::Upheld, 'new_facts', officeId: CAD_OFFICE_B);
    $this->stepUp($this->appellate->id, 'case.uphold_appeal', $other);
    (new DecideAppeal)->handle($this->appellate, $other, AppealDecision::Upheld, 'new_facts', CAD_REASONS, 'om', CAD_OFFICE_B);

    expect((new ViewCase)->handle($this->case, cadProof($this->case))['appeal_decision'])
        ->toBe(['decision' => 'upheld', 'reasons' => null, 'language' => null, 'decided_on' => cadToday()])
        ->and(cadView($this->case)->public_stage)->not->toBe('appeal')
        ->and((new ViewCase)->handle($other, cadProof($other))['appeal_decision'])
        ->toBe(['decision' => 'upheld', 'reasons' => CAD_REASONS, 'language' => 'om', 'decided_on' => cadToday()]);
});

it('gives the date of the decision in Addis Ababa', function () {
    $late = test()->case('GMS-2019-001203', CAD_OFFICE_A);
    cadForce($late, ['state' => 'closed', 'closure_reason' => 'appeal_dismissed', 'closed_at' => '2026-10-01 22:30:00+00']);
    DB::insert(
        "INSERT INTO cases.appeals (case_id, grounds_code, appellate_officer_id, decision, decision_reasons, decision_language, decided_at)
         VALUES (?, 'unfair', ?, 'dismissed', ?, 'en', '2026-10-01 22:30:00+00')",
        [$late, $this->appellate->id, CAD_REASONS],
    );

    expect(cadView($late)->appeal_decided_on)->toBe('2026-10-02');
});

it('keeps showing the decision once the tombstone clears its reasons, without their language', function () {
    $this->stepUp($this->appellate->id, 'case.dismiss_appeal', $this->case);
    (new DecideAppeal)->handle($this->appellate, $this->case, AppealDecision::Dismissed, 'decision_stands', CAD_REASONS, 'en');
    DB::update('UPDATE cases.appeals SET grounds = NULL, grounds_language = NULL, decision_reasons = NULL WHERE case_id = ?', [$this->case]);

    expect(cadView($this->case))
        ->appeal_decision->toBe('dismissed')->appeal_reasons->toBeNull()->appeal_reasons_language->toBeNull()->appeal_decided_on->toBe(cadToday());
});

it('shows the filer their own appeal, not the primary case\'s, after a merge', function () {
    $primary = cadAppealed('GMS-2019-001204');
    $this->stepUp($this->appellate->id, 'case.dismiss_appeal', $primary);
    (new DecideAppeal)->handle($this->appellate, $primary, AppealDecision::Dismissed, 'decision_stands', CAD_REASONS, 'en');
    $merged = test()->case('GMS-2019-001205', CAD_OFFICE_A);
    cadForce($merged, ['state' => 'closed', 'closure_reason' => 'merged', 'closed_at' => now()->toIso8601String(), 'primary_case_id' => $primary]);

    expect(cadView($merged))->closure_reason->toBe('appeal_dismissed')->appeal_decision->toBeNull()->appeal_reasons->toBeNull();

    // the filer's own upheld appeal stays shown after its case is merged later
    $this->stepUp($this->appellate->id, 'case.uphold_appeal', $this->case);
    (new DecideAppeal)->handle($this->appellate, $this->case, AppealDecision::Upheld, 'new_facts', officeId: CAD_OFFICE_B);
    cadForce($this->case, ['state' => 'closed', 'closure_reason' => 'merged', 'closed_at' => now()->toIso8601String(), 'primary_case_id' => $primary]);

    expect(cadView($this->case))->appeal_decision->toBe('upheld');
});
