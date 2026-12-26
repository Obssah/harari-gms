<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part l: merging a case into another (issue #480),
| T21 over TransitionCase with the primary case named by its reference
| and a step-up (#321, Q121). Fixtures by the test superuser; the site
| itself as gms_staff, so RLS and the rules apply. Synthetic staff,
| offices, cases and texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cmrStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cmr';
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

/** A case in $state in $office. */
function cmrCase(string $reference, string $office, string $state): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = ?, closure_reason = CASE WHEN ? = 'closed' THEN 'resolved' END, closed_at = CASE WHEN ? = 'closed' THEN now() END WHERE id = ?",
        [$state, $state, $state, $id],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** Reads as the test superuser, then goes back to gms_staff. */
function cmrAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** The supervisor's current authenticator code. */
function cmrCode(): string
{
    return (new Google2FA)->getCurrentOtp((string) test()->supervisor->getAppAuthenticationSecret());
}

/** @return array{0: string, 1: ?string, 2: ?string} the case's state, closure reason and primary case */
function cmrState(string $caseId): array
{
    return cmrAsOwner(fn () => [
        (string) DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$caseId]),
        DB::scalar('SELECT closure_reason FROM cases.cases WHERE id = ?', [$caseId]),
        DB::scalar('SELECT primary_case_id::text FROM cases.cases WHERE id = ?', [$caseId]),
    ]);
}

/** Merges the case into $reference as the person acting, with $code. */
function cmrMerge(string $reference, string $code): Testable
{
    return Livewire::test(CasePage::class, ['case' => test()->case])
        ->mountAction('merge_case')
        ->setActionData(['primary' => $reference, 'step_up_code' => $code])
        ->callMountedAction();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cmr');
    $this->approver = $this->staff('Approver Cmr');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CMR-A', 'Synthetic Office Cmr') RETURNING id");
    $this->elsewhere = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CMR-B', 'Synthetic Office Cmr B') RETURNING id");
    $this->officer = cmrStaff('officer.cmr@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = cmrStaff('supervisor.cmr@gms.invalid', 'supervisor', $this->office);

    $this->case = cmrCase('GMS-2019-480001', $this->office, 'investigation');
    $this->primary = cmrCase('GMS-2019-480002', $this->office, 'triage');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers merging an open case to a supervisor only', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('merge_case');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('merge_case');

    DB::statement('RESET ROLE');
    $closed = cmrCase('GMS-2019-480003', $this->office, 'closed');
    DB::statement('SET ROLE gms_staff');
    Livewire::test(CasePage::class, ['case' => $closed])
        ->assertActionHidden('merge_case');
});

it('merges the case into another with a fresh code, and lists it on the other case', function () {
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('merge_case', data: ['primary' => '', 'step_up_code' => '123456'])
        ->assertHasActionErrors(['primary' => 'required']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('merge_case', data: ['primary' => 'GMS-2019-480002', 'step_up_code' => '12345'])
        ->assertHasActionErrors(['step_up_code' => 'regex']);
    $code = cmrCode();
    cmrMerge('GMS-2019-480002', $code === '000000' ? '111111' : '000000')
        ->assertNotified('That code is not right. Try the newest code.');
    expect(cmrState($this->case))->toBe(['investigation', null, null]);

    cmrMerge(' gms-2019-480002 ', $code)
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Where the case is', 'Closed', 'Merged into', 'Open the case it was merged into'])
        ->assertSeeHtml('href="'.CasePage::urlFor($this->primary).'"')
        ->assertActionHidden('merge_case');

    expect(cmrState($this->case))->toBe(['closed', 'merged', $this->primary])
        ->and(cmrState($this->primary))->toBe(['triage', null, null]);

    Livewire::test(CasePage::class, ['case' => $this->primary])
        ->assertSeeInOrder(['Related cases', 'Merged into this case', 'GMS-2019-480001', 'merged ', 'SLA clocks']);
});

it('stops before the code is spent when no other case the person sees has the reference', function () {
    DB::statement('RESET ROLE');
    cmrCase('GMS-2019-480004', $this->elsewhere, 'investigation');
    $mention = cmrCase('GMS-2019-480006', $this->office, 'investigation');
    DB::update("UPDATE cases.cases SET description = 'Synthetic: the same as GMS-2019-480077, filed again.', description_language = 'en' WHERE id = ?", [$mention]);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->supervisor);
    $code = cmrCode();

    foreach (['GMS-2019-480004', 'GMS-2019-480001', 'GMS-2019-480077', 'GMS-2019-480099', 'x'] as $reference) {
        cmrMerge($reference, $code)
            ->assertNotified(Notification::make()->danger()->title('Not changed')->body('No other case you can see has that reference.'));
    }
    expect(cmrState($this->case))->toBe(['investigation', null, null]);

    cmrMerge('GMS-2019-480002', $code)->assertNotified('Saved');
    expect(cmrState($this->case))->toBe(['closed', 'merged', $this->primary]);
});

it('refuses a merge into a closed case', function () {
    DB::statement('RESET ROLE');
    cmrCase('GMS-2019-480005', $this->office, 'closed');
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->supervisor);

    cmrMerge('GMS-2019-480005', cmrCode())->assertNotified('Not changed');

    expect(cmrState($this->case))->toBe(['investigation', null, null]);
});

it('links the case it was merged into only for a person who may open it (Q202)', function () {
    DB::statement('RESET ROLE');
    $primary = cmrCase('GMS-2019-480009', $this->elsewhere, 'triage');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'merged', closed_at = now(), primary_case_id = ? WHERE id = ?", [$primary, $this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    $there = cmrStaff('officer.b.cmr@gms.invalid', 'case_officer', $this->elsewhere);
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$there->id, $this->office]);
    DB::statement('SET ROLE gms_staff');

    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Where the case is', 'Closed', 'Merged into', 'A case you cannot open'])
        ->assertDontSee('Open the case it was merged into');

    expect($page->html())->not->toContain($primary)
        ->and($page->instance()->overview())->toMatchArray(['merged_into' => null, 'merged_elsewhere' => true]);

    // Someone who sees both cases gets the link.
    $this->actingAs($there);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('Open the case it was merged into')
        ->assertDontSee('A case you cannot open')
        ->assertSeeHtml('href="'.CasePage::urlFor($primary).'"');
});

it('shows the two cases side by side in the merge dialog (screen C08)', function () {
    $this->actingAs($this->supervisor);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);

    $empty = $page->instance()->mergePreview(null);
    expect($empty['typed'])->toBeFalse()
        ->and($empty['other'])->toBeNull()
        ->and($empty['this']['reference'])->toBe('GMS-2019-480001')
        ->and($empty['this']['office'])->toBe('Synthetic Office Cmr')
        ->and($empty['this']['state'])->toBe('Investigation')
        ->and($empty['this']['title'])->toBe('No category yet');

    $both = $page->instance()->mergePreview(' GMS-2019-480002 ');
    expect($both['typed'])->toBeTrue()
        ->and($both['other']['reference'] ?? null)->toBe('GMS-2019-480002')
        ->and($both['other']['state'] ?? null)->toBe('Triage');

    $html = view('filament.pages.partials.case-merge', ['merge' => $both])->render();
    expect($html)->toContain('This case: closes as merged')
        ->toContain('Stays open: the citizen follows it')
        ->and(strpos($html, 'GMS-2019-480001'))->toBeLessThan((int) strpos($html, 'GMS-2019-480002'));
    expect(view('filament.pages.partials.case-merge', ['merge' => $empty])->render())
        ->toContain('Type the number of the case to merge into, and it shows here.');
});

it('shows in the merge dialog only another case the person may see', function () {
    DB::statement('RESET ROLE');
    cmrCase('GMS-2019-480003', $this->elsewhere, 'investigation');
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->supervisor);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);

    $far = $page->instance()->mergePreview('GMS-2019-480003');
    expect($far['other'])->toBeNull()->and($far['typed'])->toBeTrue()
        ->and($page->instance()->mergePreview('GMS-2019-480001')['other'])->toBeNull();
    expect(view('filament.pages.partials.case-merge', ['merge' => $far])->render())
        ->toContain('No other case with that number that you can see.')
        ->not->toContain('GMS-2019-480003');
});
