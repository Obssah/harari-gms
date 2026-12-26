<?php

use App\Filament\Admin\Pages\ReferralDirectoryPage;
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
| The D09 referral directory page (issue #424), over ReferralDestinations
| (#289). Fixtures by the test superuser; the site itself as gms_staff.
| Synthetic destinations only.
*/

/** @param  list<string>  $roles */
function rdpStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-rdp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
    }

    return $user->refresh();
}

/** @return list<string> the titles of every notification sent so far */
function rdpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function rdpOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return ?array<string, mixed> the destination with $code, as stored */
function rdpRow(string $code): ?array
{
    $row = rdpOwner(fn (): ?object => DB::selectOne(
        'SELECT code, kind, name, contact, hours, active, updated_at::text AS updated_at FROM directory.referral_destinations WHERE code = ?',
        [$code],
    ));

    return $row === null ? null : (array) $row;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rdp');
    $this->approver = $this->staff('Approver Rdp');
    $this->owner = rdpStaff('owner.rdp@gms.invalid', ['content_owner']);
    $this->admin = rdpStaff('admin.rdp@gms.invalid', ['administrator']);
    $this->ombudsman = (string) DB::scalar(
        "INSERT INTO directory.referral_destinations (code, kind, name, contact, hours) VALUES ('OMB-RDP', 'ombudsman', 'Synthetic ombudsman office', 'Synthetic address, Harar', 'Mon-Fri 08:30-17:30') RETURNING id",
    );
    DB::insert(
        "INSERT INTO config.reference_translations (entity_table, entity_id, field, locale, text, source_text, status, translated_by, approved_by, approved_at)
         VALUES ('directory.referral_destinations', ?, 'name', 'am', 'Synthetic am name', 'Synthetic ombudsman office', 'approved', ?, ?, now()),
                ('directory.referral_destinations', ?, 'hours', 'am', 'Synthetic am hours', 'Mon-Fri 08:30-17:30', 'approved', ?, ?, now()),
                ('directory.referral_destinations', ?, 'name', 'om', 'Synthetic om name', 'An older name', 'approved', ?, ?, now())",
        [$this->ombudsman, $this->granter, $this->approver, $this->ombudsman, $this->granter, $this->approver, $this->ombudsman, $this->granter, $this->approver],
    );
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets only content owners open the page', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return ReferralDirectoryPage::canAccess();
    })->call($this);

    expect([$who($this->owner), $who($this->admin)])->toBe([true, false]);
});

it('serves the directory with which translations match the English now', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->owner)->get('/admin/referral-directory')->assertOk()
        ->assertSee('OMB-RDP')
        ->assertSee('Synthetic ombudsman office')
        ->assertSee('Ombudsman')
        ->assertSee('am: name, hours')
        ->assertSee('om: none')
        ->assertSee('har: none');
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/referral-directory')->assertForbidden();
});

it('adds a destination, and keeps what was typed when the code is taken', function () {
    $this->actingAs($this->owner);

    Livewire::test(ReferralDirectoryPage::class)
        ->callAction('add', data: ['code' => 'HRC-RDP', 'kind' => 'human_rights', 'name' => 'Synthetic rights commission', 'contact' => 'Synthetic street 1', 'hours' => 'Mon-Fri 09:00-12:00'])
        ->assertHasNoActionErrors();
    Livewire::test(ReferralDirectoryPage::class)
        ->callAction('add', data: ['code' => 'OMB-RDP', 'kind' => 'court', 'name' => 'Synthetic court', 'contact' => 'Synthetic street 2'])
        ->assertActionDataSet(['code' => 'OMB-RDP', 'name' => 'Synthetic court']);
    $added = rdpRow('HRC-RDP');

    expect(rdpNotices())->toBe(['Saved', 'Not changed'])
        ->and([$added['kind'], $added['name'], $added['contact'], $added['hours'], $added['active']])
        ->toBe(['human_rights', 'Synthetic rights commission', 'Synthetic street 1', 'Mon-Fri 09:00-12:00', true])
        ->and(rdpRow('OMB-RDP')['kind'])->toBe('ombudsman');
});

it('checks the form before anything is sent', function () {
    $this->actingAs($this->owner);

    Livewire::test(ReferralDirectoryPage::class)
        ->callAction('add', data: ['code' => 'lower-case', 'kind' => 'embassy', 'name' => 'X', 'contact' => '', 'hours' => 'x'])
        ->assertHasActionErrors(['code' => 'regex', 'kind' => 'in', 'name' => 'min', 'contact' => 'required', 'hours' => 'min']);

    expect(rdpNotices())->toBe([])
        ->and(rdpRow('lower-case'))->toBeNull();
});

it('edits only what changed, and says when nothing did', function () {
    $this->actingAs($this->owner);

    Livewire::test(ReferralDirectoryPage::class)
        ->mountTableAction('edit', $this->ombudsman)
        ->assertTableActionDataSet(['kind' => 'ombudsman', 'name' => 'Synthetic ombudsman office', 'hours' => 'Mon-Fri 08:30-17:30', 'active' => true])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();
    Livewire::test(ReferralDirectoryPage::class)
        ->callTableAction('edit', $this->ombudsman, ['contact' => 'Synthetic new address, Harar', 'hours' => '   ', 'active' => false])
        ->assertHasNoTableActionErrors()
        ->assertSee('Synthetic new address, Harar');
    $row = rdpRow('OMB-RDP');

    expect(rdpNotices())->toBe(['Nothing changed', 'Saved'])
        ->and([$row['kind'], $row['name'], $row['contact'], $row['hours'], $row['active']])
        ->toBe(['ombudsman', 'Synthetic ombudsman office', 'Synthetic new address, Harar', null, false]);
    Livewire::test(ReferralDirectoryPage::class)
        ->assertSee('Not active')
        ->assertSee('am: name');
});

it('shows the database refusing a value, and keeps what was typed', function () {
    $this->actingAs($this->owner);

    Livewire::test(ReferralDirectoryPage::class)
        ->callTableAction('edit', $this->ombudsman, ['name' => str_repeat('n', 160), 'contact' => 'Synthetic   ', 'kind' => 'police'])
        ->assertHasNoTableActionErrors();
    rdpOwner(fn () => DB::statement("ALTER TABLE directory.referral_destinations ADD CONSTRAINT rdp_no_court CHECK (kind <> 'court')"));
    Livewire::test(ReferralDirectoryPage::class)
        ->callTableAction('edit', $this->ombudsman, ['kind' => 'court'])
        ->assertTableActionDataSet(['kind' => 'court']);

    expect(rdpNotices())->toBe(['Saved', 'Not changed'])
        ->and([rdpRow('OMB-RDP')['kind'], rdpRow('OMB-RDP')['contact']])->toBe(['police', 'Synthetic']);
});

it('counts English and each language whose name is approved for the current English (D09, issue #1237)', function () {
    $this->actingAs($this->owner);

    // Amharic names the current English; the Afaan Oromoo name is of an older one.
    Livewire::test(ReferralDirectoryPage::class)
        ->assertTableColumnStateSet('languages', '2 of 4 languages', $this->ombudsman);

    expect(ReferralDirectoryPage::languages(['har' => ['name' => true], 'om' => ['name' => true], 'am' => ['name' => true, 'hours' => false]]))->toBe('4 of 4 languages')
        ->and(ReferralDirectoryPage::languages([]))->toBe('1 of 4 languages');
});
