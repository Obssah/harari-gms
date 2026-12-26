<?php

use App\Actions\Audit\RecordCaseView;
use App\Actions\Cases\FindCaseByReference;
use App\Actions\Cases\ListRecentCaseViews;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\CaseWorkspacePage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| "Case workspace" in the staff menu (issue #1177): open a case by its
| number, found only in the person's own scope, and the cases they opened
| lately, from their own case.viewed events. Fixtures by the test
| superuser; the site as gms_staff, so RLS and audit.events' policy apply.
| Synthetic staff and cases only.
*/

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function cwsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** An opening of $case by $staff $days days ago, put in as the superuser with the chain trigger off (the log is append-only). */
function cwsOldView(StaffUser $staff, string $case, int $days): void
{
    cwsOwner(function () use ($staff, $case, $days) {
        DB::statement('ALTER TABLE audit.events DISABLE TRIGGER events_chain');
        DB::insert(
            "INSERT INTO audit.events (id, occurred_at, actor_kind, actor_ref, actor_role, action, case_id, prev_hash, hash)
             SELECT (SELECT coalesce(max(id), 0) FROM audit.events) + 1, now() - make_interval(days => ?),
                    'staff', ?, 'case_officer', 'case.viewed', ?, decode(repeat('ab', 32), 'hex'), decode(repeat('ab', 32), 'hex')",
            [$days, $staff->id, $case],
        );
        DB::statement('ALTER TABLE audit.events ENABLE TRIGGER events_chain');
    });
}

/** A staff member who can sign in, with $role in force in $office. */
function cwsStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Hawi '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cws';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cws');
    $this->approver = $this->staff('Approver Cws');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CWS-A', 'Synthetic Office Cws A') RETURNING id");
    $this->other = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CWS-B', 'Synthetic Office Cws B') RETURNING id");
    $this->officer = cwsStaff('officer.cws@gms.invalid', 'case_officer', $this->office);
    $this->colleague = cwsStaff('colleague.cws@gms.invalid', 'case_officer', $this->office);
    $this->clerk = cwsStaff('clerk.cws@gms.invalid', 'intake_clerk', $this->office);
    $this->mine = $this->case('HR-2026-CWS01', $this->office);
    $this->second = $this->case('HR-2026-CWS02', $this->office);
    $this->elsewhere = $this->case('HR-2026-CWS03', $this->other);
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is in the Work menu after Search, for the roles the case page opens for', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get(CaseWorkspacePage::getUrl())->assertOk()
        ->assertSee('Open a case by its number')
        ->assertSee('You have not opened a case in the past 30 days.');
    expect(CaseWorkspacePage::getNavigationGroup())->toBe('Work')
        ->and(CaseWorkspacePage::getNavigationSort())->toBe(2)
        ->and(CaseWorkspacePage::getNavigationLabel())->toBe('Case workspace');

    // A new person, a new staff session (StaffSession ties one to its person).
    StaffSession::start(session()->driver());
    $this->actingAs($this->clerk)->get(CaseWorkspacePage::getUrl())->assertForbidden();
});

it('opens a case by its number, in capital or small letters, with spaces around', function () {
    $this->actingAs($this->officer);

    Livewire::test(CaseWorkspacePage::class)
        ->set('reference', '  hr-2026-cws01 ')
        ->call('open')
        ->assertHasNoErrors()
        ->assertRedirect(CasePage::urlFor($this->mine));
});

it('says the same for a case outside the person\'s reach, one they are excluded from, and a number that does not exist', function (string $reference) {
    cwsOwner(fn () => DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->second, $this->officer->id]));
    $this->actingAs($this->officer);

    Livewire::test(CaseWorkspacePage::class)
        ->set('reference', $reference)
        ->call('open')
        ->assertNoRedirect()
        ->assertSet('notFound', true)
        ->assertSee('No case with this number is open to you.');
})->with([
    'another office' => ['HR-2026-CWS03'],
    'excluded' => ['HR-2026-CWS02'],
    'no such case' => ['HR-2026-CWS99'],
]);

it('asks for a number, and looks up nothing longer than a case number can be', function () {
    $this->actingAs($this->officer);

    Livewire::test(CaseWorkspacePage::class)
        ->set('reference', '')
        ->call('open')
        ->assertHasErrors(['reference' => 'required']);

    expect(app(FindCaseByReference::class)->handle($this->officer, str_repeat('A', FindCaseByReference::MAX_LENGTH + 1)))->toBeNull()
        ->and(app(FindCaseByReference::class)->handle($this->officer, 'HR-2026-CWS01'))->toBe($this->mine);
});

it('lists the cases the person opened lately, newest first, once each, and none another person opened', function () {
    $views = app(RecordCaseView::class);
    $views->handle($this->officer, $this->mine);
    $views->handle($this->officer, $this->second);
    $views->handle($this->officer, $this->mine);
    $views->handle($this->colleague, $this->second);
    cwsOldView($this->officer, $this->second, 2);
    $this->actingAs($this->officer);

    expect(array_column(app(ListRecentCaseViews::class)->handle($this->officer), 'reference'))->toBe(['HR-2026-CWS01', 'HR-2026-CWS02'])
        ->and(array_column(app(ListRecentCaseViews::class)->handle($this->colleague), 'reference'))->toBe(['HR-2026-CWS02']);

    Livewire::test(CaseWorkspacePage::class)
        ->assertSeeInOrder(['Cases you opened lately', 'HR-2026-CWS01', 'HR-2026-CWS02'])
        ->assertSeeHtml('href="'.CasePage::urlFor($this->mine).'"')
        ->assertSeeHtml('href="'.CasePage::urlFor($this->second).'"');
});

it('drops a case the person may no longer see, and one opened more than 30 days ago', function () {
    app(RecordCaseView::class)->handle($this->officer, $this->second);
    cwsOldView($this->officer, $this->mine, 31);
    expect(array_column(app(ListRecentCaseViews::class)->handle($this->officer), 'reference'))->toBe(['HR-2026-CWS02']);

    cwsOwner(fn () => DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->second, $this->officer->id]));

    expect(app(ListRecentCaseViews::class)->handle($this->officer))->toBe([]);
});
