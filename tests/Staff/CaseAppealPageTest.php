<?php

use App\Actions\Cases\ClaimAppeal;
use App\Actions\Cases\DecideAppeal;
use App\Actions\Cases\ListAppellateCandidates;
use App\Actions\Cases\ShowCaseAppeal;
use App\Domain\Cases\AppealDecision;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part w: the appeal on a case, with the actions to
| claim it and to uphold (T17) or dismiss (T18) it (issue #502; C10;
| issues #174, #176; Q169). Part x: both decisions need a step-up, and
| the Grievance Office head hands a claimed appeal to another eligible
| officer (issue #504). Fixtures by the test superuser; the site
| itself as gms_staff, so RLS and the cases.* rules apply. The case's lead
| office is A; the appellate officers have a regional scope, outside it.
| Synthetic staff, offices, cases and texts only.
*/

const CAP_GROUNDS = 'Synthetic: the office never repaired the water point it promised.';
const CAP_REASONS = 'Synthetic: the record shows the repair was done and checked.';

/** A staff member who can sign in, with one role in force in $office, or in the whole region (null). */
function capStaff(string $email, string $role, ?string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cap';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$user->id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** A case of office A under appeal on $grounds, with the citizen's words in Amharic, claimed by $claimant or by nobody; the site then runs as gms_staff. */
function capCase(string $reference, string $grounds = 'unfair', ?StaffUser $claimant = null, ?string $words = CAP_GROUNDS): string
{
    DB::statement('RESET ROLE');
    try {
        $id = test()->case($reference, test()->officeA);
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET state = 'appeal' WHERE id = ?", [$id]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
        DB::insert(
            'INSERT INTO cases.appeals (case_id, grounds_code, grounds, grounds_language, appellate_officer_id) VALUES (?, ?, ?, ?, ?)',
            [$id, $grounds, $words, $words === null ? null : 'am', $claimant?->id],
        );
    } finally {
        DB::statement('SET ROLE gms_staff');
    }

    return $id;
}

/** $who's current authenticator code. */
function capCode(StaffUser $who): string
{
    return (new Google2FA)->getCurrentOtp((string) $who->getAppAuthenticationSecret());
}

/** @return array<string, mixed> the case and its appeal as stored */
function capStored(string $case): array
{
    DB::statement('RESET ROLE');
    try {
        return (array) DB::selectOne(
            'SELECT c.state, c.closure_reason, c.lead_office_id::text AS office, a.appellate_officer_id::text AS officer,
                    a.decision, a.decision_reasons, a.decision_language
             FROM cases.cases c JOIN cases.appeals a ON a.case_id = c.id WHERE c.id = ?',
            [$case],
        );
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** The reason code the T17 or T18 state change of $case was recorded with. */
function capReason(string $case): string
{
    DB::statement('RESET ROLE');
    try {
        return (string) DB::scalar(
            "SELECT data->>'reason_code' FROM audit.events WHERE case_id = ? AND action = 'case.state_changed' ORDER BY id DESC LIMIT 1",
            [$case],
        );
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cap');
    $this->approver = $this->staff('Approver Cap');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CAP-A', 'Synthetic Office Cap A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CAP-B', 'Synthetic Office Cap B') RETURNING id");
    $this->closed = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-CAP-C', 'Synthetic Office Cap C', false) RETURNING id");
    $this->appellate = capStaff('appellate.cap@gms.invalid', 'appellate_officer', null);
    $this->appellate2 = capStaff('appellate2.cap@gms.invalid', 'appellate_officer', null);
    $this->insider = capStaff('insider.cap@gms.invalid', 'appellate_officer', $this->officeA);
    $this->supervisor = capStaff('supervisor.cap@gms.invalid', 'supervisor', $this->officeA);
    $this->other = capStaff('other.cap@gms.invalid', 'supervisor', $this->officeB);
    $this->head = capStaff('head.cap@gms.invalid', 'grievance_office_head', null);
    $this->appellate3 = capStaff('appellate3.cap@gms.invalid', 'appellate_officer', null);

    $this->plain = $this->case('GMS-2019-502002', $this->officeA);
    $this->case = capCase('GMS-2019-502001');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('shows the appeal: the grounds, the citizen\'s words, who claimed it and the decision with its reasons', function () {
    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->plain])
        ->assertSeeInOrder(['Appeal', 'The citizen has not appealed.', 'Audit trail'])
        ->assertDontSee('Not claimed yet');

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Appeal', 'Grounds: The decision was unfair', 'Lodged ', 'Their grounds, in their words', '· Amharic', CAP_GROUNDS, 'Not claimed yet', 'Not decided yet', 'Audit trail'])
        ->assertDontSee('The citizen has not appealed.')
        ->assertDontSee('Written reasons, for the citizen');

    (new ClaimAppeal)->handle($this->appellate, $this->case);
    capDismiss($this->appellate, $this->case, CAP_REASONS, 'om');
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Grounds: The decision was unfair', 'Claimed by Staff appellate.cap@gms.invalid', 'Dismissed ', ': the case closed', 'Written reasons, for the citizen', '· Afaan Oromoo', CAP_REASONS])
        ->assertDontSee('Not claimed yet')
        ->assertDontSee('Not decided yet');

    $silent = capCase('GMS-2019-502003', 'wrongly_closed', $this->appellate2, null);
    $this->stepUp($this->appellate2->id, 'case.uphold_appeal', $silent);
    (new DecideAppeal)->handle($this->appellate2, $silent, AppealDecision::Upheld, 'procedure_not_followed', officeId: $this->officeB);
    $this->actingAs($this->other);
    Livewire::test(CasePage::class, ['case' => $silent])
        ->assertSeeInOrder(['Grounds: The case was closed wrongly', 'Claimed by Staff appellate2.cap@gms.invalid', 'Upheld ', ': the case went back to an office for a new investigation', 'Audit trail'])
        ->assertDontSee('Their grounds, in their words')
        ->assertDontSee('Written reasons, for the citizen');

    foreach (['not_carried_out' => 'The remedy was not carried out', 'facts_ignored' => 'Facts or evidence were ignored'] as $code => $label) {
        $this->actingAs($this->supervisor);
        Livewire::test(CasePage::class, ['case' => capCase('GMS-2019-5020'.($code === 'facts_ignored' ? '11' : '10'), $code)])
            ->assertSee('Grounds: '.$label);
    }
});

it('lets an appellate officer claim an unclaimed appeal, and then only that officer decide it', function () {
    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('claim_appeal')->assertActionHidden('uphold_appeal')->assertActionHidden('dismiss_appeal');

    $this->actingAs($this->appellate);
    Livewire::test(CasePage::class, ['case' => $this->plain])->assertActionHidden('claim_appeal');
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('claim_appeal')
        ->assertActionHidden('uphold_appeal')->assertActionHidden('dismiss_appeal')
        ->assertActionExists('claim_appeal', fn (Action $a): bool => $a->getModalDescription() === 'You review this appeal and decide it. A claim is final; only the Grievance Office head can hand it to another appellate officer.')
        ->callAction('claim_appeal')
        ->assertNotified('Saved')
        ->assertSee('Claimed by Staff appellate.cap@gms.invalid')
        ->assertActionHidden('claim_appeal')
        ->assertActionVisible('uphold_appeal')->assertActionVisible('dismiss_appeal');

    expect(capStored($this->case)['officer'])->toBe($this->appellate->id);

    $this->actingAs($this->appellate2);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('claim_appeal')->assertActionHidden('uphold_appeal')->assertActionHidden('dismiss_appeal');
});

it('offers nothing on an appeal whose case left review undecided, as when the citizen withdrew', function () {
    $unclaimed = capCase('GMS-2019-502005');
    $claimed = capCase('GMS-2019-502006', claimant: $this->appellate);
    DB::statement('RESET ROLE');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'withdrawn', closed_at = now() WHERE id IN (?, ?)", [$unclaimed, $claimed]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::statement('SET ROLE gms_staff');

    $this->actingAs($this->appellate);
    Livewire::test(CasePage::class, ['case' => $unclaimed])
        ->assertSee('Not claimed yet')
        ->assertActionHidden('claim_appeal');
    Livewire::test(CasePage::class, ['case' => $claimed])
        ->assertSee('Not decided yet')
        ->assertActionHidden('uphold_appeal')->assertActionHidden('dismiss_appeal');

    $this->actingAs($this->head);
    Livewire::test(CasePage::class, ['case' => $claimed])->assertActionHidden('reassign_appeal');
});

it('refuses a claim the database does not allow, and keeps the dialog open', function () {
    $this->actingAs($this->insider);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('claim_appeal')
        ->callAction('claim_appeal')
        ->assertNotified('Not changed')
        ->assertActionMounted('claim_appeal');

    expect(capStored($this->case)['officer'])->toBeNull();
});

it('upholds the appeal to a new lead office, with or without written reasons (T17)', function () {
    (new ClaimAppeal)->handle($this->appellate, $this->case);
    $this->actingAs($this->appellate);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionExists('uphold_appeal', fn (Action $a): bool => $a->getModalDescription() === 'PUBLIC: the citizen reads the written reasons, if you write any. The case goes back to the office you pick, with a new resolution clock, for a new investigation. A decision is never changed.')
        ->mountAction('uphold_appeal')
        ->assertActionDataSet(['language' => 'en']);

    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('uphold_appeal', data: [...['office' => $this->officeB, 'reason' => 'facts_ignored', 'reasons' => '', 'language' => 'en'], ...$data]);
    $try(['office' => '', 'reason' => ''])->assertHasActionErrors(['office' => 'required', 'reason' => 'required']);
    $try(['office' => $this->closed])->assertHasActionErrors(['office' => 'in']);
    $try(['reason' => 'decision_stands'])->assertHasActionErrors(['reason' => 'in']);
    $try(['reasons' => str_repeat('a', 5001)])->assertHasActionErrors(['reasons' => 'max']);
    $try(['language' => 'und'])->assertHasActionErrors(['language' => 'in']);
    expect(capStored($this->case)['state'])->toBe('appeal');

    $code = capCode($this->appellate);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('uphold_appeal', data: ['office' => $this->officeB, 'reason' => 'facts_ignored', 'reasons' => '', 'language' => 'har', 'step_up_code' => $code === '000000' ? '111111' : '000000'])
        ->assertNotified('That code is not right. Try the newest code.')
        ->assertActionMounted('uphold_appeal');
    $try(['step_up_code' => ''])->assertHasActionErrors(['step_up_code' => 'required']);
    expect(capStored($this->case)['state'])->toBe('appeal');

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('uphold_appeal', data: ['office' => $this->officeB, 'reason' => 'facts_ignored', 'reasons' => '', 'language' => 'har', 'step_up_code' => $code])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertActionHidden('uphold_appeal')->assertActionHidden('dismiss_appeal');

    expect(capStored($this->case))->toMatchArray([
        'state' => 'assigned', 'closure_reason' => null, 'office' => $this->officeB,
        'officer' => $this->appellate->id, 'decision' => 'upheld', 'decision_reasons' => null, 'decision_language' => null,
    ])->and(capReason($this->case))->toBe('facts_ignored');

    $written = capCase('GMS-2019-502004', claimant: $this->appellate2);
    $this->actingAs($this->appellate2);
    Livewire::test(CasePage::class, ['case' => $written])
        ->callAction('uphold_appeal', data: ['office' => $this->officeB, 'reason' => 'procedure_not_followed', 'reasons' => CAP_REASONS, 'language' => 'har', 'step_up_code' => capCode($this->appellate2)])
        ->assertNotified('Saved');

    expect(capStored($written))->toMatchArray(['state' => 'assigned', 'decision' => 'upheld', 'decision_reasons' => CAP_REASONS, 'decision_language' => 'har'])
        ->and(capReason($written))->toBe('procedure_not_followed');
});

it('dismisses the appeal with written reasons in their language, and closes the case (T18)', function () {
    (new ClaimAppeal)->handle($this->appellate, $this->case);
    $this->actingAs($this->appellate);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionExists('dismiss_appeal', fn (Action $a): bool => $a->getModalDescription() === 'PUBLIC: the citizen reads the written reasons. The case closes as appeal dismissed, and there is no second appeal. A decision is never changed.')
        ->mountAction('dismiss_appeal')
        ->assertActionDataSet(['language' => 'en']);

    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('dismiss_appeal', data: [...['reason' => 'decision_stands', 'reasons' => CAP_REASONS, 'language' => 'om'], ...$data]);
    $try(['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => 'facts_ignored'])->assertHasActionErrors(['reason' => 'in']);
    $try(['reasons' => ''])->assertHasActionErrors(['reasons' => 'required']);
    $try(['reasons' => str_repeat('a', 5001)])->assertHasActionErrors(['reasons' => 'max']);
    $try(['language' => 'und'])->assertHasActionErrors(['language' => 'in']);
    expect(capStored($this->case)['state'])->toBe('appeal');

    $try(['step_up_code' => ''])->assertHasActionErrors(['step_up_code' => 'required']);
    $try(['reason' => 'grounds_not_shown', 'step_up_code' => capCode($this->appellate)])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Written reasons, for the citizen', 'Afaan Oromoo', 'Synthetic: the record shows'])
        ->assertActionHidden('dismiss_appeal');

    expect(capStored($this->case))->toMatchArray([
        'state' => 'closed', 'closure_reason' => 'appeal_dismissed', 'office' => $this->officeA,
        'decision' => 'dismissed', 'decision_reasons' => CAP_REASONS, 'decision_language' => 'om',
    ])->and(capReason($this->case))->toBe('grounds_not_shown');
});

it('lets the Grievance Office head hand a claimed appeal to another eligible officer', function () {
    $head = $this->head;
    $this->actingAs($head);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('reassign_appeal');

    (new ClaimAppeal)->handle($this->appellate, $this->case);
    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('reassign_appeal');
    $this->actingAs($this->appellate);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('reassign_appeal');

    $this->actingAs($head);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('reassign_appeal')
        ->assertActionHidden('claim_appeal')->assertActionHidden('uphold_appeal')
        ->assertActionExists('reassign_appeal', fn (Action $a): bool => $a->getModalDescription() === 'Only to an appellate officer who may review this appeal: outside the lead office, not the one who approved the decision appealed, and not excluded from the case. The officer who held it no longer decides it.');

    $try = fn (string $officer) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction('reassign_appeal', data: ['officer' => $officer]);
    $try('')->assertHasActionErrors(['officer' => 'required']);
    $try($this->appellate->id)->assertHasActionErrors(['officer' => 'in']);
    $try($this->insider->id)->assertHasActionErrors(['officer' => 'in']);
    expect(capStored($this->case)['officer'])->toBe($this->appellate->id);

    $try($this->appellate2->id)
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSee('Claimed by Staff appellate2.cap@gms.invalid');
    expect(capStored($this->case)['officer'])->toBe($this->appellate2->id);

    $this->actingAs($this->appellate);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('uphold_appeal')->assertActionHidden('dismiss_appeal');
    $this->actingAs($this->appellate2);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionVisible('uphold_appeal')->assertActionVisible('dismiss_appeal');
});

it('lists the officers an appeal can be handed to, for the Grievance Office head only', function () {
    $head = $this->head;
    $third = $this->appellate3;
    $list = fn (StaffUser $who, string $case) => (new ListAppellateCandidates)->handle($who, $case);

    expect(fn () => $list($head, $this->case))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => $list($head, $this->plain))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => $list($head, 'not-a-uuid'))->toThrow(CaseNotFound::class)
        ->and(fn () => $list($head, '00000000-0000-7000-8000-000000000000'))->toThrow(CaseNotFound::class);

    (new ClaimAppeal)->handle($this->appellate, $this->case);
    expect($list($head, $this->case))->toBe([$this->appellate2->id => 'Staff appellate2.cap@gms.invalid', $third->id => 'Staff appellate3.cap@gms.invalid'])
        ->and(fn () => $list($this->supervisor, $this->case))->toThrow(TransitionRefused::class)
        ->and(fn () => $list($this->appellate, $this->case))->toThrow(TransitionRefused::class);

    DB::statement('RESET ROLE');
    DB::insert('INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, ?)', [$this->case, $third->id, 'manual']);
    DB::statement('SET ROLE gms_staff');
    expect($list($head, $this->case))->toBe([$this->appellate2->id => 'Staff appellate2.cap@gms.invalid']);

    $left = capCase('GMS-2019-502007', claimant: $this->appellate);
    DB::statement('RESET ROLE');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'withdrawn', closed_at = now() WHERE id = ?", [$left]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::statement('SET ROLE gms_staff');
    expect(fn () => $list($head, $left))->toThrow(TransitionNotAllowed::class);
});

it('refuses an appeal decision without a fresh step-up, and spends none on a refusal', function () {
    (new ClaimAppeal)->handle($this->appellate, $this->case);

    expect(fn () => capDecide($this->appellate, $this->case, AppealDecision::Upheld))->toThrow(StepUpRequired::class)
        ->and(fn () => capDecide($this->appellate, $this->case, AppealDecision::Dismissed))->toThrow(StepUpRequired::class)
        ->and(capStored($this->case)['state'])->toBe('appeal');

    $this->stepUp($this->appellate->id, 'case.dismiss_appeal', $this->case);
    expect(fn () => capDecide($this->appellate, $this->case, AppealDecision::Upheld))->toThrow(StepUpRequired::class)
        ->and(fn () => capDecide($this->appellate2, $this->case, AppealDecision::Dismissed))->toThrow(TransitionRefused::class)
        ->and(capDecide($this->appellate, $this->case, AppealDecision::Dismissed))->toBe('T18')
        ->and(capStored($this->case)['decision'])->toBe('dismissed');
});

it('reads the appeal of a case the person can see, and nothing else', function () {
    $read = fn (StaffUser $who, string $case) => (new ShowCaseAppeal)->handle($who, $case);

    expect($read($this->supervisor, $this->plain))->toBeNull()
        ->and($read($this->supervisor, $this->case))->toMatchArray([
            'grounds_code' => 'unfair', 'grounds' => CAP_GROUNDS, 'grounds_language' => 'am',
            'officer_id' => null, 'officer_name' => null, 'decision' => null, 'decision_reasons' => null, 'decision_language' => null, 'decided_at' => null,
        ])
        ->and(fn () => $read($this->other, $this->case))->toThrow(CaseNotFound::class)
        ->and(fn () => $read($this->supervisor, 'not-a-uuid'))->toThrow(CaseNotFound::class)
        ->and(fn () => $read($this->supervisor, '00000000-0000-7000-8000-000000000000'))->toThrow(CaseNotFound::class);

    (new ClaimAppeal)->handle($this->appellate, $this->case);
    expect($read($this->supervisor, $this->case))->toMatchArray(['officer_id' => $this->appellate->id, 'officer_name' => 'Staff appellate.cap@gms.invalid']);
});

/** Dismisses an appeal as $who, outside the page. */
function capDismiss(StaffUser $who, string $case, string $reasons, string $language): void
{
    test()->stepUp($who->id, 'case.dismiss_appeal', $case);
    (new DecideAppeal)->handle($who, $case, AppealDecision::Dismissed, 'decision_stands', $reasons, $language);
}

/** Decides an appeal as $who, outside the page, with no step-up of its own. */
function capDecide(StaffUser $who, string $case, AppealDecision $decision): string
{
    return (new DecideAppeal)->handle($who, $case, $decision, 'decision_stands', CAP_REASONS, 'en', $decision === AppealDecision::Upheld ? test()->officeB : null);
}

it('shows the appellate officer the original decision beside the citizen\'s appeal and rating (screen C10)', function () {
    DB::statement('RESET ROLE');
    DB::insert("INSERT INTO cases.ratings (case_id, score, comment, comment_language) VALUES (?, 2, 'Synthetic: nothing has happened in 45 days.', 'en')", [$this->case]);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->appellate);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);
    $review = $page->instance()->appealReview();

    expect($review)->not->toBeNull()
        ->and(array_column($review['decisions'] ?? [], 'name'))->toBe(['claim_appeal'])
        ->and($review['original']['title'] ?? null)->toBe('No earlier decision is recorded on this case.')
        ->and($review['rating']['score'] ?? null)->toBe('2 – Poor')
        ->and($review['deadline']['value'] ?? null)->toBeString();

    $page->assertSeeInOrder([
        'Appeal review',
        'Appeal deadline',
        'Original decision',
        'No earlier decision is recorded on this case.',
        'The citizen\'s appeal',
        'Rating: 2 – Poor',
        'Synthetic: nothing has happened in 45 days.',
        'Grounds:',
        'Not claimed yet',
        'Where the case is',
    ]);
    expect(html_entity_decode($page->html(), ENT_QUOTES))->toContain("mountAction('claim_appeal')");
});

it('offers the decisions in the review panel once the officer claimed it, and no panel to others', function () {
    $claimed = capCase('GMS-2019-502003', claimant: $this->appellate);

    $this->actingAs($this->appellate);
    $review = Livewire::test(CasePage::class, ['case' => $claimed])->instance()->appealReview();
    expect(array_column($review['decisions'] ?? [], 'name'))->toBe(['uphold_appeal', 'dismiss_appeal'])
        ->and($review)->toHaveKey('rating', null);

    $this->actingAs($this->supervisor);
    $page = Livewire::test(CasePage::class, ['case' => $claimed]);
    expect($page->instance()->appealReview())->toBeNull();
    $page->assertDontSee('Appeal review');
});
