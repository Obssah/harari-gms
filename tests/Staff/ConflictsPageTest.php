<?php

use App\Actions\Cases\ClearConflict;
use App\Actions\Cases\DeclareConflict;
use App\Actions\Cases\DeclareConflictAboutOfficial;
use App\Filament\Pages\ConflictsPage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C11 conflicts page (issue #540; issues #218 and #228; Q77; Q82).
| Anyone who handles cases declares a conflict about an official and
| loses sight of the cases that name them; the list shows their own
| declarations and, to a supervisor, those they may read; a supervisor
| clears someone else's open one with a reason and a step-up. Fixtures by
| the test superuser; the site itself as gms_staff, so RLS and the
| cases.* rules apply. Synthetic staff, offices, officials, cases and
| texts only.
*/

const CFP_REASON = 'Synthetic: the clerk is my brother-in-law.';
const CFP_CLEARED = 'Synthetic: the clerk moved to another region.';

/** A staff member who can sign in, with one role in force in $office. */
function cfpStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cfp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$user->id, $role, 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** A position in a unit of $office, and an official in it; returns the official's id. */
function cfpOfficial(string $office, string $code, string $title, string $name, bool $active = true): string
{
    $unit = DB::scalar('SELECT id FROM directory.units WHERE office_id = ?', [$office])
        ?? DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-1', 'Synthetic unit') RETURNING id", [$office]);
    $position = DB::scalar('INSERT INTO directory.positions (unit_id, code, title, rank) VALUES (?, ?, ?, 2) RETURNING id', [$unit, $code, $title]);

    return (string) DB::scalar(
        'INSERT INTO directory.officials (position_id, display_name, active) VALUES (?, ?, ?) RETURNING id',
        [$position, $name, $active],
    );
}

/** $who's current authenticator code. */
function cfpCode(StaffUser $who): string
{
    return (new Google2FA)->getCurrentOtp((string) $who->getAppAuthenticationSecret());
}

/** @return list<array<string, mixed>> the declarations as stored, oldest first */
function cfpStored(): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            'SELECT case_id::text AS case, official_id::text AS official, staff_id::text AS staff, reason, cleared_by::text AS cleared_by, clear_reason FROM cases.conflict_declarations ORDER BY declared_at, id',
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** When the declaration was made, or cleared, as the page shows it. */
function cfpTime(string $id, string $column): string
{
    DB::statement('RESET ROLE');
    try {
        return MyWorkPage::time((string) DB::scalar("SELECT {$column} FROM cases.conflict_declarations WHERE id = ?", [$id]));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cfp');
    $this->approver = $this->staff('Approver Cfp');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CFP-A', 'Synthetic Office Cfp A') RETURNING id");
    $this->closed = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-CFP-C', 'Synthetic Office Cfp C', false) RETURNING id");
    $this->officer = cfpStaff('officer.cfp@gms.invalid', 'case_officer', $this->officeA);
    $this->officer2 = cfpStaff('officer2.cfp@gms.invalid', 'case_officer', $this->officeA);
    $this->supervisor = cfpStaff('supervisor.cfp@gms.invalid', 'supervisor', $this->officeA);
    $this->head = cfpStaff('head.cfp@gms.invalid', 'office_head', $this->officeA);
    $this->auditor = cfpStaff('auditor.cfp@gms.invalid', 'auditor', $this->officeA);

    $this->clerk = cfpOfficial($this->officeA, 'P-CLERK', 'Synthetic clerk', 'Synthetic Clerk Cfp');
    $this->gone = cfpOfficial($this->officeA, 'P-GONE', 'Synthetic retired post', 'Synthetic Gone Cfp', active: false);
    $this->shut = cfpOfficial($this->closed, 'P-SHUT', 'Synthetic closed post', 'Synthetic Shut Cfp');

    $this->case = $this->case('GMS-2019-540001', $this->officeA);
    $this->plainCase = $this->case('GMS-2019-540002', $this->officeA);
    DB::insert(
        "INSERT INTO cases.case_parties (case_id, office_id, official_id, added_by, added_role) VALUES (?, ?, ?, ?, 'case_officer')",
        [$this->case, $this->officeA, $this->clerk, $this->officer2->id],
    );
    DB::statement('SET ROLE gms_staff');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for everyone who handles cases, and not for an auditor', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return ConflictsPage::canAccess();
    })->call($this);

    expect(ConflictsPage::canAccess())->toBeFalse()
        ->and([$who($this->officer), $who($this->supervisor), $who($this->head), $who($this->auditor)])->toBe([true, true, true, false]);

    StaffSession::start(session()->driver());
    $this->actingAs($this->officer)->get('/conflicts')->assertOk()->assertSee('Conflicts of interest')->assertSee('No conflict declarations');
});

it('refuses the page over HTTP to an auditor', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->auditor)->get('/conflicts')->assertForbidden();
});

it('lets an officer declare a conflict about an official, and then hides the cases that name them', function () {
    expect($this->visibleTo($this->officer->id))->toBe(['GMS-2019-540001', 'GMS-2019-540002']);

    $this->actingAs($this->officer);
    Livewire::test(ConflictsPage::class)
        ->assertSeeInOrder(['Declare a conflict of interest about an official here; declare one about a single case on its page.', 'No conflict declarations'])
        ->assertActionVisible('declare_official')
        ->assertActionExists('declare_official', fn (Action $a): bool => $a->getModalDescription() === 'You lose sight at once of every case that names the official, and of any case that names them later, until a supervisor clears your declaration. A supervisor reads your reason.');
    $page = Livewire::test(ConflictsPage::class)->instance();
    expect((fn (): array => $this->offices())->call($page))->toBe([$this->officeA => 'Synthetic Office Cfp A'])
        ->and((fn (string $office): array => $this->officialsOf($office))->call($page, $this->officeA))->toBe([$this->clerk => 'Synthetic Clerk Cfp, Synthetic clerk'])
        ->and((fn (string $office): array => $this->officialsOf($office))->call($page, $this->closed))->toBe([]);

    $try = fn (array $data) => Livewire::test(ConflictsPage::class)
        ->callAction('declare_official', data: [...['office' => $this->officeA, 'official' => $this->clerk, 'reason' => CFP_REASON], ...$data]);
    $try(['office' => '', 'official' => '', 'reason' => ''])->assertHasActionErrors(['office' => 'required', 'official' => 'required', 'reason' => 'required']);
    $try(['office' => $this->closed, 'official' => $this->shut])->assertHasActionErrors(['office' => 'in', 'official' => 'in']);
    $try(['official' => $this->gone])->assertHasActionErrors(['official' => 'in']);
    $try(['reason' => str_repeat('x', 1001)])->assertHasActionErrors(['reason' => 'max']);
    expect(cfpStored())->toBe([]);

    $try([])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Synthetic Clerk Cfp', CFP_REASON, 'You, ', 'Open'])
        ->assertDontSee('No conflict declarations')
        ->assertTableActionHidden('clear', (string) DB::scalar('SELECT id FROM cases.conflict_declarations'));

    expect(cfpStored())->toBe([['case' => null, 'official' => $this->clerk, 'staff' => $this->officer->id, 'reason' => CFP_REASON, 'cleared_by' => null, 'clear_reason' => null]])
        ->and($this->visibleTo($this->officer->id))->toBe(['GMS-2019-540002']);

    Livewire::test(ConflictsPage::class)
        ->callAction('declare_official', data: ['office' => $this->officeA, 'official' => $this->clerk, 'reason' => CFP_REASON])
        ->assertNotified('Not changed')
        ->assertActionMounted('declare_official');
    expect(cfpStored())->toHaveCount(1);
});

it('shows a supervisor every declaration they may read, and lets them clear someone else\'s open one with a step-up', function () {
    $mine = app(DeclareConflictAboutOfficial::class)->handle($this->supervisor, $this->clerk, 'Synthetic: I trained the clerk.');
    $theirs = app(DeclareConflictAboutOfficial::class)->handle($this->officer, $this->clerk, CFP_REASON);
    $onCase = (new DeclareConflict)->handle($this->officer2, $this->plainCase, 'Synthetic: the complainant is my cousin.');

    $this->actingAs($this->officer2);
    Livewire::test(ConflictsPage::class)
        ->assertSeeInOrder(['A case', 'Synthetic: the complainant is my cousin.', 'You, '.cfpTime($onCase, 'declared_at'), 'Open'])
        ->assertDontSee([CFP_REASON, 'Synthetic: I trained the clerk.'])
        ->assertTableActionHidden('clear', $onCase);

    $this->actingAs($this->supervisor);
    Livewire::test(ConflictsPage::class)
        ->assertSeeInOrder([
            'A case', 'Synthetic: the complainant is my cousin.', 'Staff officer2.cfp@gms.invalid, '.cfpTime($onCase, 'declared_at'), 'Open',
            'Synthetic Clerk Cfp', CFP_REASON, 'Staff officer.cfp@gms.invalid, '.cfpTime($theirs, 'declared_at'), 'Open',
            'Synthetic Clerk Cfp', 'Synthetic: I trained the clerk.', 'You, '.cfpTime($mine, 'declared_at'), 'Open',
        ])
        ->assertTableActionVisible('clear', $theirs)
        ->assertTableActionVisible('clear', $onCase)
        ->assertTableActionHidden('clear', $mine)
        ->assertTableActionExists('clear', fn (Action $a): bool => $a->getModalDescription() === 'The person who declared sees the cases concerned again. The declaration, and why it was cleared, are kept.', $theirs);

    $try = fn (string $id, array $data) => Livewire::test(ConflictsPage::class)
        ->callTableAction('clear', $id, [...['reason' => CFP_CLEARED], ...$data]);
    $try($theirs, ['reason' => '', 'step_up_code' => '123456'])->assertHasTableActionErrors(['reason' => 'required']);
    $try($theirs, ['reason' => str_repeat('x', 1001), 'step_up_code' => '123456'])->assertHasTableActionErrors(['reason' => 'max']);
    $try($theirs, ['step_up_code' => ''])->assertHasTableActionErrors(['step_up_code' => 'required']);
    $code = cfpCode($this->supervisor);
    $try($theirs, ['step_up_code' => $code === '000000' ? '111111' : '000000'])
        ->assertNotified('That code is not right. Try the newest code.');
    expect(array_column(cfpStored(), 'cleared_by'))->toBe([null, null, null])
        ->and($this->visibleTo($this->officer->id))->toBe(['GMS-2019-540002']);

    $try($theirs, ['step_up_code' => $code])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Saved')
        ->assertSee('Cleared '.cfpTime($theirs, 'cleared_at').': '.CFP_CLEARED)
        ->assertTableActionHidden('clear', $theirs);

    expect(cfpStored()[1])->toBe(['case' => null, 'official' => $this->clerk, 'staff' => $this->officer->id, 'reason' => CFP_REASON, 'cleared_by' => $this->supervisor->id, 'clear_reason' => CFP_CLEARED])
        ->and($this->visibleTo($this->officer->id))->toBe(['GMS-2019-540001', 'GMS-2019-540002']);
});

it('clears a declaration on a case with a step-up for that case', function () {
    $onCase = (new DeclareConflict)->handle($this->officer2, $this->plainCase, 'Synthetic: the complainant is my cousin.');

    $this->actingAs($this->supervisor);
    Livewire::test(ConflictsPage::class)
        ->callTableAction('clear', $onCase, ['reason' => CFP_CLEARED, 'step_up_code' => cfpCode($this->supervisor)])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Saved')
        ->assertSee('Cleared '.cfpTime($onCase, 'cleared_at').': '.CFP_CLEARED);

    expect(cfpStored())->toBe([['case' => $this->plainCase, 'official' => null, 'staff' => $this->officer2->id, 'reason' => 'Synthetic: the complainant is my cousin.', 'cleared_by' => $this->supervisor->id, 'clear_reason' => CFP_CLEARED]]);
});

it('reads the declarations afresh, so one cleared meanwhile is no longer offered', function () {
    $theirs = app(DeclareConflictAboutOfficial::class)->handle($this->officer, $this->clerk, CFP_REASON);

    $this->actingAs($this->supervisor);
    $page = Livewire::test(ConflictsPage::class)->assertTableActionVisible('clear', $theirs)->assertSee('Open');
    DB::statement('RESET ROLE');
    $other = cfpStaff('supervisor2.cfp@gms.invalid', 'supervisor', $this->officeA);
    DB::statement('SET ROLE gms_staff');
    $this->stepUp($other->id, ClearConflict::STEP_UP_ACTION, null);
    app(ClearConflict::class)->handle($other, $theirs, 'Synthetic: cleared by the other supervisor.');

    $page->call('$refresh')
        ->assertTableActionHidden('clear', $theirs)
        ->assertSee('Cleared '.cfpTime($theirs, 'cleared_at').': Synthetic: cleared by the other supervisor.');
    expect(cfpStored()[0]['cleared_by'])->toBe($other->id);
});
