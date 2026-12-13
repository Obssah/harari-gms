<?php

use App\Actions\Sla\ConfirmClockChange;
use App\Actions\Sla\ListClockChanges;
use App\Domain\Cases\CaseNotFound;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page: a clock change after a category or urgent change
| (issue #538), over ListClockChanges and ConfirmClockChange (#198;
| sla-escalation.md §2.3; Q67). Fixtures by the test superuser; the site
| itself as gms_staff, so RLS and the rules apply. Synthetic staff,
| offices, categories, policies and reasons only. Cases are registered
| at the test's start under the region's standard policy (21 days).
*/

const CCG_REASON = 'Synthetic: the burst main makes this case urgent now.';

/** A staff member who can sign in, with one role in force in $office. */
function ccgStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-ccg';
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

/** Runs $read as the test superuser and goes back to gms_staff. */
function ccgAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** The resolution days of the case's own policy version. */
function ccgDays(string $case): int
{
    return (int) ccgAsOwner(fn () => DB::scalar(
        'SELECT v.resolution_days FROM cases.cases c JOIN sla.sla_policy_versions v ON v.id = c.sla_policy_version_id WHERE c.id = ?',
        [$case],
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Ccg');
    $this->approver = $this->staff('Approver Ccg');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CCG-A', 'Synthetic Office Ccg') RETURNING id");
    $this->officer = ccgStaff('officer.ccg@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = ccgStaff('supervisor.ccg@gms.invalid', 'supervisor', $this->office);
    $this->head = ccgStaff('head.ccg@gms.invalid', 'office_head', $this->office);

    $this->case = $this->case('GMS-2019-538001', $this->office);
    $this->urgent = $this->case('GMS-2019-538002', $this->office);
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id = ?', [$this->urgent]);

    // A category with its own standard policy, 30 days, published before the case was registered.
    $category = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('ccg_water', 'Synthetic category') RETURNING id");
    DB::insert("INSERT INTO sla.sla_policies (category_id, priority) VALUES (?, 'standard')", [$category]);
    DB::insert(
        "INSERT INTO sla.sla_policy_versions (policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
            appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel, no_reply_days_without_channel, reopen_days,
            at_risk_pct, extension_max_days, extension_max_count, created_at)
         SELECT p.id, 1, 3, 3, 30, 30, 14, 2, 14, 28, 90, 75, 21, 2, now() - interval '1 day'
         FROM sla.sla_policies p WHERE p.category_id = ?",
        [$category],
    );
    $this->recategorised = $this->case('GMS-2019-538003', $this->office);
    DB::update('UPDATE cases.cases SET category_id = ? WHERE id = ?', [$category, $this->recategorised]);

    // Urgent too, but with nothing to confirm: resolved; registered before any
    // policy; registered before the category's policy was published.
    $this->resolved = $this->case('GMS-2019-538004', $this->office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'resolved', state_changed_at = now() WHERE id = ?", [$this->resolved]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    $this->ancient = $this->case('GMS-2019-538005', $this->office);
    $this->early = $this->case('GMS-2019-538006', $this->office);
    DB::update('UPDATE cases.cases SET is_urgent = true WHERE id IN (?, ?)', [$this->resolved, $this->ancient]);
    DB::update("UPDATE cases.cases SET created_at = '2000-01-01' WHERE id = ?", [$this->ancient]);
    DB::update("UPDATE cases.cases SET category_id = ?, created_at = now() - interval '2 days' WHERE id = ?", [$category, $this->early]);
    $this->gone = $this->case('GMS-2019-538007', $this->office);
    DB::update('UPDATE cases.cases SET is_urgent = true, tombstoned_at = now() WHERE id = ?', [$this->gone]);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('shows nothing and offers nothing while the case follows its policy', function () {
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('confirm_clock_change')
        ->assertDontSee('Clock changes')
        ->assertDontSee('A clock change is waiting');
});

it('says no change is waiting once the resolution clock stopped, or when the case had no other policy when registered', function () {
    $this->actingAs($this->supervisor);

    foreach ([$this->resolved, $this->ancient, $this->early] as $case) {
        Livewire::test(CasePage::class, ['case' => $case])
            ->assertActionHidden('confirm_clock_change')
            ->assertDontSee('A clock change is waiting');
        expect(app(ListClockChanges::class)->handle($this->supervisor, $case))->toBe(['waiting' => false, 'changes' => []]);
    }
    expect(app(ListClockChanges::class)->handle($this->supervisor, $this->urgent))->toBe(['waiting' => true, 'changes' => []]);
});

it('reads no clock changes of a case the person cannot see, or that is gone', function () {
    $other = (string) ccgAsOwner(fn () => DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CCG-B', 'Synthetic Office Ccg B') RETURNING id"));
    $elsewhere = ccgAsOwner(fn () => $this->case('GMS-2019-538008', $other));

    foreach ([$elsewhere, $this->gone, 'not-a-case'] as $case) {
        expect(fn () => app(ListClockChanges::class)->handle($this->supervisor, $case))->toThrow(CaseNotFound::class);
    }
    $waiting = fn (string $case): mixed => StaffContext::run($this->supervisor->id, fn () => DB::scalar('SELECT sla.clock_change_waiting(?::uuid)', [$case]));
    expect([$waiting($elsewhere), $waiting($this->gone), $waiting($this->urgent)])->toBe([null, null, true]);
});

it('says a clock change is waiting, and offers it only to a supervisor or office head', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->urgent])
        ->assertSee('Clock changes')
        ->assertSee('A clock change is waiting: the clocks still follow the policy the case was registered with, not that of its category and urgent flag now.')
        ->assertActionHidden('confirm_clock_change');

    $this->actingAs($this->head);
    Livewire::test(CasePage::class, ['case' => $this->urgent])->assertActionVisible('confirm_clock_change');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->urgent])->assertActionVisible('confirm_clock_change');
    Livewire::test(CasePage::class, ['case' => $this->recategorised])->assertActionVisible('confirm_clock_change');
});

it('confirms the change with a reason, and lists it', function () {
    $this->actingAs($this->supervisor);
    expect(ccgDays($this->urgent))->toBe(21);

    Livewire::test(CasePage::class, ['case' => $this->urgent])
        ->callAction('confirm_clock_change', ['reason' => CCG_REASON])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertActionHidden('confirm_clock_change')
        ->assertDontSee('A clock change is waiting')
        ->assertSeeInOrder(['Clock changes', '21 days to resolve, now 5 days', CCG_REASON, 'Confirmed by Staff supervisor.ccg@gms.invalid'])
        ->assertSee('Confirmed by Staff supervisor.ccg@gms.invalid, '.MyWorkPage::time((string) ccgAsOwner(fn () => DB::scalar('SELECT confirmed_at FROM sla.policy_changes WHERE case_id = ?', [$this->urgent]))));

    expect(ccgDays($this->urgent))->toBe(5)
        ->and(ccgAsOwner(fn () => DB::select('SELECT reason, confirmed_by, confirmed_role FROM sla.policy_changes WHERE case_id = ?', [$this->urgent])))
        ->toEqual([(object) ['reason' => CCG_REASON, 'confirmed_by' => $this->supervisor->id, 'confirmed_role' => 'supervisor']]);

    Livewire::test(CasePage::class, ['case' => $this->recategorised])
        ->callAction('confirm_clock_change', ['reason' => CCG_REASON])
        ->assertHasNoActionErrors()
        ->assertSee('21 days to resolve, now 30 days');
    expect(ccgDays($this->recategorised))->toBe(30);
});

it('moves the case to its category\'s policy as it stood when the case was registered', function () {
    // Registered long ago, under a category whose policy then gave 30 days; it gives 40 days now.
    $old = ccgAsOwner(function (): string {
        $category = (string) DB::scalar("INSERT INTO config.categories (key, name) VALUES ('ccg_roads', 'Synthetic category') RETURNING id");
        DB::insert("INSERT INTO sla.sla_policies (category_id, priority) VALUES (?, 'standard')", [$category]);
        foreach ([[1, 30, '2000-06-01'], [2, 40, (string) DB::scalar("SELECT (now() - interval '1 hour')::text")]] as [$version, $days, $at]) {
            DB::insert(
                'INSERT INTO sla.sla_policy_versions (policy_id, version, ack_paper_working_days, first_response_working_days, resolution_days,
                    appeal_days, rating_window_days, transfer_cap, no_reply_days_with_channel, no_reply_days_without_channel, reopen_days,
                    at_risk_pct, extension_max_days, extension_max_count, created_at)
                 SELECT p.id, ?, 3, 3, ?, 30, 14, 2, 14, 28, 90, 75, 21, 2, ?::timestamptz
                 FROM sla.sla_policies p WHERE p.category_id = ?',
                [$version, $days, $at, $category],
            );
        }
        $case = $this->case('GMS-2019-538009', $this->office);
        DB::update("UPDATE cases.cases SET category_id = ?, created_at = '2000-07-01' WHERE id = ?", [$category, $case]);

        return $case;
    });

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $old])
        ->assertSee('A clock change is waiting')
        ->callAction('confirm_clock_change', ['reason' => CCG_REASON])
        ->assertHasNoActionErrors()
        ->assertSee('21 days to resolve, now 30 days')
        ->assertDontSee('A clock change is waiting')
        ->assertActionHidden('confirm_clock_change');
    expect(ccgDays($old))->toBe(30)
        ->and(app(ListClockChanges::class)->handle($this->supervisor, $old)['waiting'])->toBeFalse();
});

it('lists the changes newest first, and asks for a reason of 10 characters or more', function () {
    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->urgent])
        ->callAction('confirm_clock_change', ['reason' => 'Too short'])
        ->assertHasActionErrors(['reason' => 'min']);
    expect(ccgDays($this->urgent))->toBe(21);

    Livewire::test(CasePage::class, ['case' => $this->urgent])->callAction('confirm_clock_change', ['reason' => CCG_REASON])->assertHasNoActionErrors();
    ccgAsOwner(fn () => DB::update('UPDATE cases.cases SET is_urgent = false WHERE id = ?', [$this->urgent]));
    Livewire::test(CasePage::class, ['case' => $this->urgent])
        ->assertSee('A clock change is waiting')
        ->callAction('confirm_clock_change', ['reason' => 'Synthetic: the main was mended the same day.'])
        ->assertHasNoActionErrors()
        ->assertSeeInOrder(['5 days to resolve, now 21 days', 'Synthetic: the main was mended the same day.', '21 days to resolve, now 5 days', CCG_REASON]);
});

it('refuses a change another supervisor confirmed meanwhile, and shows it', function () {
    $this->actingAs($this->supervisor);
    $page = Livewire::test(CasePage::class, ['case' => $this->urgent])->assertActionVisible('confirm_clock_change');

    app(ConfirmClockChange::class)->handle($this->head, $this->urgent, CCG_REASON);

    $page->callAction('confirm_clock_change', ['reason' => 'Synthetic: a second confirmation.'])
        ->assertNotNotified('Saved')
        ->assertSee('Confirmed by Staff head.ccg@gms.invalid');
    expect(ccgAsOwner(fn () => DB::scalar('SELECT count(*) FROM sla.policy_changes WHERE case_id = ?', [$this->urgent])))->toBe(1);
});
