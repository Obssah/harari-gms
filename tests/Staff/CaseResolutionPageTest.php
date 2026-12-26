<?php

use App\Actions\Cases\ProposeResolution;
use App\Filament\Pages\CasePage;
use App\Filament\Support\StepUpCode;
use App\Models\StaffUser;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part f: the resolution (C09) (issue #468). The
| officer proposes it (T11, ProposeResolution); a supervisor approves it
| with a step-up (T12) or returns it with a reason (T13). Fixtures by the
| test superuser; the site itself as gms_staff, so RLS and the rules
| apply. Synthetic staff, offices, cases and texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function crpStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-crp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user;
}

/** A case in investigation, in Amharic, accepted by $officer. */
function crpCase(string $reference, string $office, StaffUser $officer): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation', locale = 'am' WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$id, $office, $officer->id],
    );

    return $id;
}

/** Reads as the test superuser, then goes back to gms_staff. */
function crpAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** The officer's proposal, made as the officer. */
function crpPropose(): string
{
    return app(ProposeResolution::class)->handle(
        test()->officer, test()->case, 'case_officer', 'partly_remedied',
        '[am] synthetic explanation: the office has issued the certificate.', 'The office answers within ten working days.', 'crp_late',
    );
}

/** The supervisor's current authenticator code. */
function crpCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

/** @return array{0: string, 1: ?string, 2: ?string} the case's state, and its proposal's decision and decider */
function crpDecision(): array
{
    return crpAsOwner(fn () => [
        (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [test()->case]),
        DB::scalar('SELECT decision FROM cases.resolution_proposals WHERE case_id = ?', [test()->case]),
        DB::scalar('SELECT decided_by FROM cases.resolution_proposals WHERE case_id = ?', [test()->case]),
    ]);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Crp');
    $this->approver = $this->staff('Approver Crp');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CRP-A', 'Synthetic Office Crp') RETURNING id");
    $this->officer = crpStaff('officer.crp@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = crpStaff('supervisor.crp@gms.invalid', 'supervisor', $this->office);
    DB::insert("INSERT INTO config.root_causes (code, kind, label, active) VALUES ('crp_late', 'service', 'Synthetic: a late service', true), ('crp_old', 'law', 'Synthetic: a retired cause', false)");

    $this->case = crpCase('GMS-2019-468001', $this->office, $this->officer);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers the proposal to the officer, and the decision to the supervisor once it is proposed', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('No resolution has been proposed yet.')
        ->assertActionVisible('propose_resolution')
        ->assertActionHidden('approve_resolution')
        ->assertActionHidden('return_proposal');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('propose_resolution')
        ->assertActionHidden('approve_resolution');

    crpPropose();

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('approve_resolution')
        ->assertActionVisible('return_proposal')
        ->assertActionHidden('propose_resolution');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('propose_resolution')
        ->assertActionHidden('approve_resolution');

    expect(CasePage::outcomes())->toBe(['remedied' => 'Put right', 'partly_remedied' => 'Partly put right', 'not_upheld' => 'Not upheld: no fault found'])
        ->and(CasePage::returnReasons())->toBe([
            'needs_detail' => 'The proposal needs more detail',
            'more_investigation' => 'More investigation is needed',
            'explanation_unclear' => 'The explanation to the citizen is not clear',
            'wrong_outcome' => 'The outcome does not fit the findings',
        ]);
});

it('proposes a resolution in the case language, and lists it waiting for a decision', function () {
    $this->actingAs($this->officer);

    $page = Livewire::test(CasePage::class, ['case' => $this->case]);
    expect($page->instance()->caseLanguage())->toBe('Amharic');

    $page->mountAction('propose_resolution')
        ->setActionData([
            'outcome' => 'remedied',
            'explanation' => '  [am] synthetic explanation: the certificate is ready.  ',
            'corrective_action' => 'Synthetic: the office now answers within ten working days.',
            'root_cause' => 'crp_late',
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Pending approval'])
        ->assertActionHidden('propose_resolution');

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder([
            'Resolution proposals',
            'Put right, proposed by Staff officer.crp@gms.invalid',
            'Waiting for a decision',
            'What the citizen is told',
            '· Amharic',
            '[am] synthetic explanation: the certificate is ready.',
            'Corrective action',
            'Synthetic: the office now answers within ten working days.',
            'Root cause: Synthetic: a late service',
            'Internal notes',
        ]);

    expect(crpAsOwner(fn () => DB::select(
        'SELECT outcome_code, citizen_explanation, explanation_locale, corrective_action, root_cause_code, proposed_by, decision FROM cases.resolution_proposals WHERE case_id = ?',
        [$this->case],
    )))->toEqual([(object) [
        'outcome_code' => 'remedied',
        'citizen_explanation' => '[am] synthetic explanation: the certificate is ready.',
        'explanation_locale' => 'am',
        'corrective_action' => 'Synthetic: the office now answers within ten working days.',
        'root_cause_code' => 'crp_late',
        'proposed_by' => $this->officer->id,
        'decision' => null,
    ]]);
});

it('asks for the outcome and both texts, takes no root cause, and offers only active causes', function () {
    $this->actingAs($this->officer);

    $proposal = ['outcome' => 'not_upheld', 'explanation' => '[am] synthetic explanation.', 'corrective_action' => 'None needed.'];
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction('propose_resolution', data: [...$proposal, ...$data]);

    $try(['outcome' => null])->assertHasActionErrors(['outcome' => 'required']);
    $try(['outcome' => 'closed'])->assertHasActionErrors(['outcome' => 'in']);
    $try(['explanation' => ''])->assertHasActionErrors(['explanation' => 'required']);
    $try(['explanation' => str_repeat('a', 4001)])->assertHasActionErrors(['explanation' => 'max']);
    $try(['corrective_action' => ''])->assertHasActionErrors(['corrective_action' => 'required']);
    $try(['corrective_action' => str_repeat('a', 2001)])->assertHasActionErrors(['corrective_action' => 'max']);
    $try(['root_cause' => 'crp_old'])->assertHasActionErrors(['root_cause' => 'in']);

    expect(crpAsOwner(fn () => DB::scalar('SELECT count(*) FROM cases.resolution_proposals WHERE case_id = ?', [$this->case])))->toBe(0);

    $try(['root_cause' => null])->assertHasNoActionErrors()->assertNotified('Saved');
    expect(crpAsOwner(fn () => DB::select('SELECT outcome_code, root_cause_code FROM cases.resolution_proposals WHERE case_id = ?', [$this->case])))
        ->toEqual([(object) ['outcome_code' => 'not_upheld', 'root_cause_code' => null]]);
});

it('approves the resolution with a fresh code, and not with a wrong one', function () {
    crpPropose();
    $this->actingAs($this->supervisor);

    $code = crpCode($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('approve_resolution', data: ['step_up_code' => $code === '000000' ? '111111' : '000000'])
        ->assertNotified('That code is not right. Try the newest code.')
        ->assertActionMounted('approve_resolution');
    expect(crpDecision())->toBe(['pending_approval', null, null]);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('approve_resolution', data: ['step_up_code' => '12345'])
        ->assertHasActionErrors(['step_up_code' => 'regex']);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionExists('approve_resolution', fn (Action $action): bool => $action->getModalDescription() === 'The case is resolved and the citizen is told the outcome. You cannot approve a proposal you made.')
        ->mountAction('approve_resolution')
        ->setActionData(['step_up_code' => $code])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Resolved'])
        ->assertActionHidden('approve_resolution')
        ->assertActionHidden('return_proposal');

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Resolution proposals', 'Partly put right, proposed by Staff officer.crp@gms.invalid', 'Approved', '· Staff supervisor.crp@gms.invalid', 'Internal notes']);

    expect(crpDecision())->toBe(['resolved', 'approved', $this->supervisor->id])
        ->and(crpAsOwner(fn () => DB::scalar("SELECT count(*) FROM audit.events WHERE case_id = ? AND action = 'case.state_changed' AND actor_ref = ? AND data->>'to' = 'resolved'", [$this->case, $this->supervisor->id])))->toBe(1);
});

it('returns the proposal with a reason, and the officer may propose again', function () {
    crpPropose();
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('return_proposal', data: ['reason' => null])
        ->assertHasActionErrors(['reason' => 'required']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('return_proposal', data: ['reason' => 'too_long'])
        ->assertHasActionErrors(['reason' => 'in']);
    expect(crpDecision())->toBe(['pending_approval', null, null]);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->mountAction('return_proposal')
        ->setActionData(['reason' => 'more_investigation'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Investigation'])
        ->assertSeeInOrder(['Resolution proposals', 'Returned', 'Internal notes'])
        ->assertActionHidden('return_proposal');

    expect(crpDecision())->toBe(['investigation', 'returned', $this->supervisor->id])
        ->and(crpAsOwner(fn () => DB::scalar("SELECT data->>'reason_code' FROM audit.events WHERE case_id = ? AND action = 'case.state_changed' AND data->>'to' = 'investigation' AND actor_ref = ?", [$this->case, $this->supervisor->id])))->toBe('more_investigation');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('propose_resolution');
});

it('shows the waiting proposal beside Approve and Return to the supervisor (screen C09)', function () {
    $this->actingAs($this->officer);
    crpPropose();

    $this->actingAs($this->supervisor);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);
    $approval = $page->instance()->approval();

    expect($approval)->not->toBeNull()
        ->and(array_column($approval['decisions'] ?? [], 'name'))->toBe(['approve_resolution', 'return_proposal'])
        ->and(array_column($approval['decisions'] ?? [], 'label'))->toBe(['Approve and resolve', 'Return to the officer'])
        ->and($approval['proposal']['explanation'] ?? null)->toBe('[am] synthetic explanation: the office has issued the certificate.');

    $page->assertSeeInOrder([
        'Waiting for your approval',
        'proposed by Staff officer.crp@gms.invalid',
        'What the citizen is told',
        '[am] synthetic explanation: the office has issued the certificate.',
        'Corrective action',
        'The office answers within ten working days.',
        'Root cause: Synthetic: a late service',
        'Approve and resolve',
        'Return to the officer',
        'Where the case is',
    ]);
    expect(html_entity_decode($page->html(), ENT_QUOTES))->toContain("mountAction('approve_resolution')")
        ->toContain("mountAction('return_proposal')");
});

it('shows no approval panel to the proposer, nor before a proposal', function () {
    $this->actingAs($this->supervisor);
    expect(Livewire::test(CasePage::class, ['case' => $this->case])->instance()->approval())->toBeNull();

    $this->actingAs($this->officer);
    crpPropose();
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);

    expect($page->instance()->approval())->toBeNull();
    $page->assertDontSee('Waiting for your approval')->assertDontSee('console-case-approval', false);
});

it('names the action and the case above the code field of the approval dialog (screen C01b)', function () {
    $this->actingAs($this->officer);
    crpPropose();

    $this->actingAs($this->supervisor);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);

    expect(StepUpCode::summary($page->instance()))->toBeNull();

    $page->mountAction('approve_resolution');
    $summary = StepUpCode::summary($page->instance());

    expect($summary)->not->toBeNull()
        ->and($page->instance()->stepUpCaseReference())->toBe('GMS-2019-468001');

    $html = (string) $summary?->render();
    expect($html)->toContain('class="console-step-up"')
        ->and($html)->toContain('Approve the resolution')
        ->and($html)->toContain('GMS-2019-468001')
        ->and(strpos($html, 'Approve the resolution'))->toBeLessThan(strpos($html, 'GMS-2019-468001'));

    $dialog = $page->instance()->getSchema((string) $page->instance()->getMountedActionSchemaName())?->toHtml() ?? '';
    expect(strpos($dialog, 'class="console-step-up"'))->toBeInt()
        ->toBeLessThan(strpos($dialog, 'Authenticator code'));
});
