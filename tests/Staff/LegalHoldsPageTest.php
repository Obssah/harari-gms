<?php

use App\Actions\Audit\LegalHolds;
use App\Domain\Audit\LegalHoldReason;
use App\Domain\Audit\LegalHoldScope;
use App\Filament\Admin\Pages\LegalHoldsPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Database\StaffContext;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C21 legal holds page (issue #562; issue #82; data-model.md §9; Q47;
| Q172), over LegalHolds. Synthetic staff, cases and reasons; fixtures by
| the test superuser; the site as gms_staff.
*/

const LHP_REASON = 'Synthetic: a court has asked for the file to be kept.';

const LHP_LIFT = 'Synthetic: the court released the file.';

/** A staff member with $role; with a regional case scope when $scoped. */
function lhpStaff(string $email, string $role, bool $scoped = true): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-lhp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$user->id, $role, test()->granter, test()->approver],
    );
    if ($scoped) {
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$user->id]);
    }

    return $user->refresh();
}

/** @return list<string> the titles and bodies of the notices sent since the last call */
function lhpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** $who's current authenticator code. */
function lhpCode(StaffUser $who): string
{
    // Each step-up in a test stands for a fresh code, so forget the last one taken.
    Cache::flush();

    return (new Google2FA)->getCurrentOtp((string) $who->getAppAuthenticationSecret());
}

/** A hold placed by $who, with a fresh step-up, as the page does. */
function lhpPlace(StaffUser $who, LegalHoldScope $scope, ?string $target, LegalHoldReason $reason = LegalHoldReason::Litigation): string
{
    StaffContext::run($who->id, fn () => DB::select(
        'SELECT access.record_step_up(?, ?::uuid)',
        [LegalHolds::PLACE_ACTION, $scope === LegalHoldScope::Case ? $target : null],
    ));

    return app(LegalHolds::class)->place($who, $scope, $target, $reason, LHP_REASON);
}

/** The holds as the auditor reads them, by id. */
function lhpHolds(): array
{
    return array_column(app(LegalHolds::class)->list(test()->auditor), null, 'id');
}

function lhpTime(string $at): string
{
    return CarbonImmutable::parse($at)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Lhp');
    $this->approver = $this->staff('Approver Lhp');
    $this->dpo = lhpStaff('dpo.lhp@gms.invalid', 'dpo');
    $this->dpo2 = lhpStaff('dpo2.lhp@gms.invalid', 'dpo');
    $this->auditor = lhpStaff('auditor.lhp@gms.invalid', 'auditor');
    $this->admin = lhpStaff('admin.lhp@gms.invalid', 'administrator');
    $this->blind = lhpStaff('blind.lhp@gms.invalid', 'auditor', scoped: false);
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-LHP', 'Synthetic held office') RETURNING id");
    $this->case = $this->case('GMS-2026-562001', $this->office);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for the auditor and the DPO only', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return LegalHoldsPage::canAccess();
    })->call($this);

    expect([$who($this->dpo), $who($this->auditor), $who($this->admin)])->toBe([true, true, false])
        ->and(LegalHoldsPage::getNavigationLabel())->toBe('Legal holds');

    StaffSession::start(session()->driver());
    $this->actingAs($this->auditor)->get('/admin/legal-holds')->assertOk()
        ->assertSee('Legal holds')->assertSee('keeps cases from every retention and deletion step')->assertSee('No legal hold yet.');
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/legal-holds')->assertForbidden();
});

it('lists each hold, open ones first and newest first, with what it covers and who placed and lifted it', function () {
    $all = lhpPlace($this->dpo, LegalHoldScope::All, null, LegalHoldReason::Audit);
    StaffContext::run($this->auditor->id, fn () => DB::select('SELECT access.record_step_up(?, NULL)', [LegalHolds::RELEASE_ACTION]));
    app(LegalHolds::class)->release($this->auditor, $all, null, LHP_LIFT);
    $case = lhpPlace($this->dpo, LegalHoldScope::Case, $this->case);
    $office = lhpPlace($this->dpo, LegalHoldScope::Office, $this->office, LegalHoldReason::Regulator);
    $gone = lhpPlace($this->dpo, LegalHoldScope::Office, '00000000-0000-4000-8000-0000000005a2', LegalHoldReason::Other);
    $holds = lhpHolds();

    $this->actingAs($this->auditor);
    $page = Livewire::test(LegalHoldsPage::class);
    $rows = $page->instance()->rows();

    expect(array_keys($rows))->toBe([$gone, $office, $case, $all])
        ->and($rows[$case])->toMatchArray([
            'covers' => 'Case GMS-2026-562001', 'why' => 'A court case: '.LHP_REASON,
            'placed' => 'Staff dpo.lhp@gms.invalid, '.lhpTime($holds[$case]['placed_at']), 'state' => 'In force',
        ])
        ->and($rows[$office])->toMatchArray(['covers' => 'Every case of OFF-LHP · Synthetic held office', 'why' => 'A regulator asked: '.LHP_REASON])
        ->and($rows[$gone])->toMatchArray(['covers' => 'Every case of an office no longer listed', 'why' => 'Another reason: '.LHP_REASON])
        ->and($rows[$all])->toMatchArray([
            'covers' => 'Every case', 'why' => 'An audit: '.LHP_REASON,
            'state' => 'Lifted by Staff auditor.lhp@gms.invalid, '.lhpTime((string) $holds[$all]['released_at']).': '.LHP_LIFT,
        ]);

    $table = $page->instance()->getTable();
    expect(array_map(fn (string $column): mixed => $table->getColumn($column)?->getLabel(), ['covers', 'why', 'placed', 'state']))
        ->toBe(['Covers', 'Why', 'Placed by', 'Status']);
    $color = fn (string $id): mixed => $table->getColumn('state')?->record($rows[$id])->getColor($rows[$id]['state']);
    expect([$color($case), $color($all)])->toBe(['warning', null]);

    $page->assertSee('Case GMS-2026-562001')->assertSee('In force')->assertSee(LHP_LIFT)
        ->assertActionHidden('place')->assertTableActionVisible('lift', $case)->assertTableActionHidden('lift', $all);

    // An auditor with no case scope sees the hold, not the case's reference.
    $this->actingAs($this->blind);
    expect(Livewire::test(LegalHoldsPage::class)->instance()->rows()[$case]['covers'])->toBe('One case you do not see');
});

it('lets the DPO place a hold on a case by its reference, on an office or on every case, with a fresh code', function () {
    $this->actingAs($this->dpo);

    Livewire::test(LegalHoldsPage::class)
        ->assertSee('No legal hold yet.')
        ->callAction('place', data: [
            'scope' => 'case', 'case_reference' => ' gms-2026-562001 ', 'reason_code' => 'litigation', 'reason' => LHP_REASON,
            'step_up_code' => lhpCode($this->dpo),
        ])
        ->assertHasNoActionErrors()->assertSee('Case GMS-2026-562001')->assertDontSee('No legal hold yet.');
    expect(lhpNotices())->toBe(['Saved']);

    Livewire::test(LegalHoldsPage::class)
        ->callAction('place', data: [
            'scope' => 'office', 'office_id' => $this->office, 'reason_code' => 'investigation', 'reason' => LHP_REASON,
            'step_up_code' => lhpCode($this->dpo),
        ]);
    expect(lhpNotices())->toBe(['Saved']);
    Livewire::test(LegalHoldsPage::class)
        ->callAction('place', data: ['scope' => 'all', 'reason_code' => 'audit', 'reason' => LHP_REASON, 'step_up_code' => lhpCode($this->dpo)]);
    expect(lhpNotices())->toBe(['Saved']);

    $byScope = array_column(lhpHolds(), null, 'scope_kind');
    expect($byScope['case'])->toMatchArray(['case_id' => $this->case, 'office_id' => null, 'reason_code' => 'litigation', 'placed_by' => $this->dpo->id])
        ->and($byScope['office'])->toMatchArray(['case_id' => null, 'office_id' => $this->office, 'reason_code' => 'investigation'])
        ->and($byScope['all'])->toMatchArray(['case_id' => null, 'office_id' => null, 'reason_code' => 'audit', 'reason' => LHP_REASON])
        ->and(app(LegalHolds::class)->caseOnHold($this->case))->toBeTrue();
});

it('says why a hold cannot be placed', function () {
    $this->actingAs($this->dpo);
    $place = fn (array $data) => Livewire::test(LegalHoldsPage::class)->callAction('place', data: [
        'scope' => 'case', 'case_reference' => 'GMS-2026-562001', 'reason_code' => 'litigation', 'reason' => LHP_REASON, 'step_up_code' => '', ...$data,
    ]);

    $place(['case_reference' => 'GMS-2026-569999', 'step_up_code' => lhpCode($this->dpo)]);
    expect(lhpNotices())->toBe(['Not changed No case you can see has that reference.']);
    // A case the DPO is excluded from is one they cannot see.
    DB::statement('RESET ROLE');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'declaration')", [$this->case, $this->dpo->id]);
    DB::statement('SET ROLE gms_staff');
    $place(['step_up_code' => lhpCode($this->dpo)]);
    expect(lhpNotices())->toBe(['Not changed No case you can see has that reference.']);

    $code = lhpCode($this->dpo);
    $place(['scope' => 'all', 'step_up_code' => $code === '000000' ? '111111' : '000000']);
    expect(lhpNotices())->toBe(['That code is not right. Try the newest code.']);

    $place(['scope' => '', 'reason_code' => '', 'reason' => 'short'])
        ->assertHasActionErrors(['scope' => 'required', 'reason_code' => 'required', 'reason' => 'min', 'step_up_code' => 'required']);
    $place(['case_reference' => '', 'step_up_code' => '12345'])->assertHasActionErrors(['case_reference' => 'required', 'step_up_code' => 'regex']);
    $place(['scope' => 'office', 'office_id' => ''])->assertHasActionErrors(['office_id' => 'required']);
    $place(['scope' => 'office', 'office_id' => '00000000-0000-4000-8000-0000000005a2'])->assertHasActionErrors(['office_id' => 'in']);
    $place(['reason_code' => 'whim'])->assertHasActionErrors(['reason_code' => 'in']);
    // Only active offices are offered.
    DB::statement('RESET ROLE');
    DB::insert("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-LHP-OLD', 'Synthetic closed office', false)");
    DB::statement('SET ROLE gms_staff');
    expect((fn (): mixed => $this->offices())->call(Livewire::test(LegalHoldsPage::class)->instance()))
        ->toBe([$this->office => 'OFF-LHP · Synthetic held office']);
    Livewire::test(LegalHoldsPage::class)->mountAction('place')
        ->fillForm(['scope' => 'case'])->assertFormFieldVisible('case_reference')->assertFormFieldHidden('office_id')
        ->fillForm(['scope' => 'office'])->assertFormFieldHidden('case_reference')->assertFormFieldVisible('office_id')
        ->fillForm(['scope' => 'all'])->assertFormFieldHidden('case_reference')->assertFormFieldHidden('office_id');

    expect(lhpHolds())->toBe([]);
});

it('lets an auditor or another DPO lift a hold, never the DPO who placed it', function () {
    $case = lhpPlace($this->dpo, LegalHoldScope::Case, $this->case);
    $all = lhpPlace($this->dpo, LegalHoldScope::All, null);

    $this->actingAs($this->dpo);
    Livewire::test(LegalHoldsPage::class)->assertActionVisible('place')
        ->assertTableActionHidden('lift', $case)->assertTableActionHidden('lift', $all);

    $this->actingAs($this->auditor);
    Livewire::test(LegalHoldsPage::class)
        ->callTableAction('lift', $case, ['reason' => 'short', 'step_up_code' => ''])
        ->assertHasTableActionErrors(['reason' => 'min', 'step_up_code' => 'required']);
    $code = lhpCode($this->auditor);
    Livewire::test(LegalHoldsPage::class)
        ->callTableAction('lift', $case, ['reason' => LHP_LIFT, 'step_up_code' => $code === '000000' ? '111111' : '000000']);
    expect(lhpNotices())->toBe(['That code is not right. Try the newest code.'])
        ->and(lhpHolds()[$case]['released_at'])->toBeNull();

    Livewire::test(LegalHoldsPage::class)
        ->callTableAction('lift', $case, ['reason' => LHP_LIFT, 'step_up_code' => lhpCode($this->auditor)])
        ->assertHasNoTableActionErrors()->assertSee(LHP_LIFT)->assertTableActionHidden('lift', $case);
    expect(lhpNotices())->toBe(['Saved'])
        ->and(lhpHolds()[$case])->toMatchArray(['released_by' => $this->auditor->id, 'release_reason' => LHP_LIFT])
        ->and(app(LegalHolds::class)->caseOnHold($this->case))->toBeTrue();

    $this->actingAs($this->dpo2);
    Livewire::test(LegalHoldsPage::class)
        ->callTableAction('lift', $all, ['reason' => LHP_LIFT, 'step_up_code' => lhpCode($this->dpo2)])
        ->assertHasNoTableActionErrors();
    expect(lhpNotices())->toBe(['Saved'])
        ->and(lhpHolds()[$all]['released_by'])->toBe($this->dpo2->id)
        ->and(app(LegalHolds::class)->caseOnHold($this->case))->toBeFalse();
});

it('offers no change once the role has ended, while the page is open', function () {
    $all = lhpPlace($this->dpo2, LegalHoldScope::All, null);
    $this->actingAs($this->dpo);
    $page = Livewire::test(LegalHoldsPage::class)->assertActionVisible('place')->assertTableActionVisible('lift', $all);

    DB::statement('RESET ROLE');
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->dpo->id]);
    DB::statement('SET ROLE gms_staff');

    $page->assertActionHidden('place')->assertTableActionHidden('lift', $all);
    expect(lhpHolds()[$all]['released_at'])->toBeNull();
});
