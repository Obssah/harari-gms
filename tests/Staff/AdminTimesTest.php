<?php

use App\Filament\Admin\Pages\AiSwitchesPage;
use App\Filament\Admin\Pages\ChannelSettingsPage;
use App\Filament\Admin\Pages\FeatureFlagsPage;
use App\Filament\Admin\Pages\HotlineNumbers;
use App\Filament\Admin\Pages\RoleRequestsPage;
use App\Filament\Admin\Pages\SlaPoliciesPage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The admin tables show a time in Addis Ababa, to the minute, as the rest
| of the console does (i18n.md §6.1), never the database's raw UTC value
| with its microseconds (issue #1263). Synthetic people only.
*/

beforeEach(function () {
    $granter = $this->staff('Granter Atm');
    $approver = $this->staff('Approver Atm');
    $admin = new StaffUser(['name' => 'Admin Atm', 'email' => 'admin.atm@gms.invalid']);
    $admin->password_hash = 'synthetic-password-atm';
    $admin->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $admin->mfa_confirmed_at = now();
    $admin->save();
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, 'administrator', 'region', ?, ?)",
        [$admin->id, $granter, $approver],
    );
    $this->admin = $admin->refresh();
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

it('shows the time of an admin table in Addis Ababa, to the minute', function (string $page, string $name) {
    $column = Livewire::test($page)->assertOk()->instance()->getTable()->getColumn($name);

    expect($column)->toBeInstanceOf(TextColumn::class)
        ->and($column->formatState('2026-12-28 10:05:03.774438+00'))->toBe('2026-12-28 13:05')
        ->and($column->formatState('2026-12-31 22:30:00+00'))->toBe('2027-01-01 01:30');
})->with([
    'Channels: changed at' => [ChannelSettingsPage::class, 'changed_at'],
    'SLA policies: published at' => [SlaPoliciesPage::class, 'published_at'],
    'AI switches: changed at' => [AiSwitchesPage::class, 'changed_at'],
    'Feature flags: changed at' => [FeatureFlagsPage::class, 'changed_at'],
    'Hotlines: changed at' => [HotlineNumbers::class, 'changed_at'],
    'Role requests: requested at' => [RoleRequestsPage::class, 'requested_at'],
]);

it('shows a channel\'s change time on the table as on its card, not the raw value', function () {
    DB::statement('RESET ROLE');
    DB::update("UPDATE config.channel_settings SET changed_by = ?, changed_at = '2026-12-28 10:05:03.774438+00' WHERE channel = 'email'", [$this->admin->id]);
    DB::statement('SET ROLE gms_staff');

    Livewire::test(ChannelSettingsPage::class)
        ->assertOk()
        ->assertSee('2026-12-28 13:05')
        ->assertDontSee('10:05')
        ->assertDontSee('774438');
});
