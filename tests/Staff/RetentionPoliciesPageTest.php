<?php

use App\Filament\Admin\Pages\RetentionPoliciesPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The D10 retention policies page (issue #440; Q108), over
| RetentionPolicies (#295). Fixtures by the test superuser; the site
| itself as gms_staff. ⚠ The periods are working values (Q11, LQ-16).
*/

const RPG_REASON = 'Synthetic reason: the retention schedule was revised.';

function rpgStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-rpg';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$user->id, $role, test()->granter, test()->approver],
    );

    return $user->refresh();
}

function rpgCode(StaffUser $user): string
{
    return (new Google2FA)->getCurrentOtp((string) $user->getAppAuthenticationSecret());
}

function rpgWrongCode(StaffUser $user): string
{
    return rpgCode($user) === '000000' ? '111111' : '000000';
}

/** @return list<string> the titles and bodies of every notification sent so far */
function rpgNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** The class as "keep_for reason", as stored. */
function rpgPolicy(string $class): string
{
    DB::statement('RESET ROLE');
    try {
        $row = DB::selectOne('SELECT keep_for::text AS keep_for, coalesce(change_reason, \'-\') AS reason FROM config.retention_policies WHERE retention_class = ?', [$class]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }

    return "{$row->keep_for} {$row->reason}";
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rpg');
    $this->approver = $this->staff('Approver Rpg');
    $this->dpo = rpgStaff('dpo.rpg@gms.invalid', 'dpo');
    $this->auditor = rpgStaff('auditor.rpg@gms.invalid', 'auditor');
    $this->admin = rpgStaff('admin.rpg@gms.invalid', 'administrator');
    DB::insert(
        "INSERT INTO config.retention_policies (retention_class, keep_for, then_do, is_default) VALUES ('rpg_long', interval '10 years 6 months', 'anonymise', false)",
    );
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets only the DPO open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return RetentionPoliciesPage::canAccess();
    })->call($this);

    expect([$who($this->dpo), $who($this->auditor), $who($this->admin)])->toBe([true, false, false]);
});

it('refuses the page over HTTP to an auditor', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->auditor)->get('/admin/retention-policies')->assertForbidden();
});

it('lists each class, the default first, with its period and what follows', function () {
    $this->actingAs($this->dpo);

    Livewire::test(RetentionPoliciesPage::class)
        ->assertSeeInOrder(['standard', 'The default for new cases', '5 years', '5 years', 'Becomes a tombstone', 'As installed', 'rpg_long', '10 years 6 months'])
        ->mountTableAction('change', 'rpg_long')
        ->assertTableActionDataSet(['years' => 10, 'months' => 6]);
});

it('reads years and months from a period, and words them', function () {
    expect(RetentionPoliciesPage::period('5 years'))->toBe([5, 0])
        ->and(RetentionPoliciesPage::period('1 year 1 mon'))->toBe([1, 1])
        ->and(RetentionPoliciesPage::period('7 mons'))->toBe([0, 7])
        ->and(RetentionPoliciesPage::periodText(1, 1))->toBe('1 year 1 month')
        ->and(RetentionPoliciesPage::periodText(2, 11))->toBe('2 years 11 months')
        ->and(RetentionPoliciesPage::periodText(0, 0))->toBe('—');
});

it('lengthens a period at once, with a reason and a code, and shows it at once', function () {
    $this->actingAs($this->dpo);

    Livewire::test(RetentionPoliciesPage::class)
        ->callTableAction('change', 'standard', ['years' => 7, 'months' => 0, 'reason' => RPG_REASON, 'step_up_code' => rpgCode($this->dpo)])
        ->assertHasNoTableActionErrors()
        ->assertSeeInOrder(['standard', '7 years', '7 years', 'Staff dpo.rpg@gms.invalid', RPG_REASON])
        ->assertDontSee('The shorter period applies in full');

    expect(rpgNotices())->toBe(['Saved'])
        ->and(rpgPolicy('standard'))->toBe('7 years '.RPG_REASON);
});

it('changes the months alone', function () {
    $this->actingAs($this->dpo);

    Livewire::test(RetentionPoliciesPage::class)
        ->callTableAction('change', 'rpg_long', ['years' => 10, 'months' => 9, 'reason' => RPG_REASON, 'step_up_code' => rpgCode($this->dpo)])
        ->assertHasNoTableActionErrors();

    expect(rpgNotices())->toBe(['Saved'])
        ->and(rpgPolicy('rpg_long'))->toBe('10 years 9 mons '.RPG_REASON);
});

it('shortens a period, and says when the shorter one applies in full', function () {
    $this->actingAs($this->dpo);

    Livewire::test(RetentionPoliciesPage::class)
        ->callTableAction('change', 'rpg_long', ['years' => 2, 'months' => 3, 'reason' => RPG_REASON, 'step_up_code' => rpgCode($this->dpo)])
        ->assertHasNoTableActionErrors()
        ->assertSeeInOrder(['rpg_long', '2 years 3 months', '10 years 6 months', 'The shorter period applies in full from ']);

    expect(rpgNotices())->toBe(['Saved'])
        ->and(rpgPolicy('rpg_long'))->toBe('2 years 3 mons '.RPG_REASON);
});

it('says nothing changed without spending a code', function () {
    $this->actingAs($this->dpo);

    Livewire::test(RetentionPoliciesPage::class)
        ->callTableAction('change', 'rpg_long', ['years' => 10, 'months' => 6, 'reason' => RPG_REASON, 'step_up_code' => rpgWrongCode($this->dpo)]);

    expect(rpgNotices())->toBe(['Nothing changed'])
        ->and(rpgPolicy('rpg_long'))->toBe('10 years 6 mons -');
});

it('changes nothing on a wrong code', function () {
    $this->actingAs($this->dpo);

    Livewire::test(RetentionPoliciesPage::class)
        ->callTableAction('change', 'standard', ['years' => 6, 'months' => 0, 'reason' => RPG_REASON, 'step_up_code' => rpgWrongCode($this->dpo)])
        ->assertTableActionDataSet(['years' => 6, 'reason' => RPG_REASON]);

    expect(rpgNotices())->toBe(['That code is not right. Try the newest code.'])
        ->and(rpgPolicy('standard'))->toBe('5 years -');
});

it('checks the form, and shows the database refusing a period, keeping what was typed', function () {
    $this->actingAs($this->dpo);

    Livewire::test(RetentionPoliciesPage::class)
        ->callTableAction('change', 'standard', ['years' => 31, 'months' => 12, 'reason' => 'short', 'step_up_code' => ''])
        ->assertHasTableActionErrors(['years' => 'max', 'months' => 'max', 'reason' => 'min', 'step_up_code' => 'required']);
    Livewire::test(RetentionPoliciesPage::class)
        ->callTableAction('change', 'standard', ['years' => '', 'months' => -1, 'reason' => RPG_REASON, 'step_up_code' => '12345'])
        ->assertHasTableActionErrors(['years' => 'required', 'months' => 'min', 'step_up_code' => 'regex']);
    Livewire::test(RetentionPoliciesPage::class)
        ->callTableAction('change', 'standard', ['years' => '2.5', 'months' => 0, 'reason' => RPG_REASON, 'step_up_code' => '123456'])
        ->assertHasTableActionErrors(['years' => 'integer']);
    Livewire::test(RetentionPoliciesPage::class)
        ->callTableAction('change', 'standard', ['years' => 0, 'months' => 6, 'reason' => RPG_REASON, 'step_up_code' => rpgCode($this->dpo)])
        ->assertTableActionDataSet(['years' => 0, 'months' => 6]);

    expect(rpgNotices())->toBe(['Not changed A retention period is 1 to 30 years.'])
        ->and(rpgPolicy('standard'))->toBe('5 years -');
});

it('shows the database refusing the change to someone no longer the DPO', function () {
    DB::statement('RESET ROLE');
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION public.rpg_refuse() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
          RAISE EXCEPTION 'synthetic refusal' USING ERRCODE = '42501';
        END
        $$;
        CREATE TRIGGER rpg_refuse BEFORE UPDATE ON config.retention_policies
          FOR EACH ROW EXECUTE FUNCTION public.rpg_refuse();
        SQL);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->dpo);

    Livewire::test(RetentionPoliciesPage::class)
        ->callTableAction('change', 'standard', ['years' => 6, 'months' => 0, 'reason' => RPG_REASON, 'step_up_code' => rpgCode($this->dpo)]);

    expect(rpgNotices())->toBe(['Not changed Only the DPO changes a retention period.'])
        ->and(rpgPolicy('standard'))->toBe('5 years -');
});

it('shows the database not finding the class', function () {
    DB::statement('RESET ROLE');
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION public.rpg_gone() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
          RAISE EXCEPTION 'synthetic: no such class' USING ERRCODE = 'P0002';
        END
        $$;
        CREATE TRIGGER rpg_gone BEFORE UPDATE ON config.retention_policies
          FOR EACH ROW EXECUTE FUNCTION public.rpg_gone();
        SQL);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->dpo);

    Livewire::test(RetentionPoliciesPage::class)
        ->callTableAction('change', 'rpg_long', ['years' => 12, 'months' => 0, 'reason' => RPG_REASON, 'step_up_code' => rpgCode($this->dpo)]);

    expect(rpgNotices())->toBe(['Not changed No retention class has that name.'])
        ->and(rpgPolicy('rpg_long'))->toBe('10 years 6 mons -');
});

it('says a legal hold stops the deletion in every class, and how many are in force (D10, issue #1237)', function () {
    DB::statement('RESET ROLE');
    DB::insert(
        "INSERT INTO audit.legal_holds (scope_kind, reason_code, reason, placed_by, place_step_up_grant_id) VALUES ('all', 'other', 'Synthetic: kept for a review.', ?, gen_random_uuid())",
        [$this->dpo->id],
    );
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->dpo);

    Livewire::test(RetentionPoliciesPage::class)
        ->assertSeeInOrder(['1 legal hold is in force: the cases it covers wait.', 'Open Legal holds', 'Legal hold', 'Waits for any hold'])
        ->assertTableColumnStateSet('legal_hold', 'Waits for any hold', 'rpg_long');
});
