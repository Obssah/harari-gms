<?php

use App\Actions\Intake\DeskOffices;
use App\Actions\Messaging\SendReceiptCopies;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Filament\Pages\DeskFilingPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Messaging\NoticeGateways;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C14 desk filing page (issue #568; Q83; ADR-0027, proposed; Q174),
| for intake clerks. Synthetic staff, offices, phones and complaints; the
| site runs as gms_staff, the receipt sender as the test superuser with a
| fake gateway. The receipt is read only from the fake gateway, to check
| that the page never holds it.
*/

/** A staff member who can sign in, with $role across the region, or in $office, in force since 2020. */
function dfpStaff(string $email, string $role, ?string $office = null): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-dfp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$user->id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver, '2020-01-01 00:00:00+00'],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** @return list<string> the notices sent since the last call, title and body */
function dfpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** @param array<string, mixed> $overrides */
function dfpForm(array $overrides = []): array
{
    return array_merge([
        'office_id' => test()->officeA,
        'channel' => 'assisted',
        'free_notice' => true,
        'locale' => 'om',
        'description' => 'Synthetic complaint taken at the desk: the water office has not answered for a month.',
        'description_language' => 'om',
        'incident_date' => '2026-11-20',
        'identity' => 'anonymous',
        'phone' => '0911 22 33 44',
        'phone_again' => '0911 22 33 44',
        'pin' => '492107',
        'pin_again' => '492107',
    ], $overrides);
}

/** Runs the receipt sender once, as the worker would; returns the texts sent so far. */
function dfpSend(): array
{
    DB::statement('RESET ROLE');
    try {
        app(SendReceiptCopies::class)->handle('sms');
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
    $gateway = app(NoticeGateways::class)->for('sms');

    return $gateway instanceof FakeNoticeGateway ? $gateway->sent : [];
}

beforeEach(function () {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['sms', 'email'],
    ]);
    $this->granter = $this->staff('Granter Dfp');
    $this->approver = $this->staff('Approver Dfp');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DFP-A', 'Synthetic Office Dfp A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DFP-B', 'Synthetic Office Dfp B') RETURNING id");
    $this->officeC = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-DFP-C', 'Synthetic Office Dfp C', false) RETURNING id");
    $this->clerk = dfpStaff('clerk.dfp@gms.invalid', 'intake_clerk', $this->officeA);
    $this->regionClerk = dfpStaff('region-clerk.dfp@gms.invalid', 'intake_clerk');
    $this->officer = dfpStaff('officer.dfp@gms.invalid', 'case_officer');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for intake clerks only', function () {
    DB::statement('SET ROLE gms_staff');
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return DeskFilingPage::canAccess();
    })->call($this);

    expect(DeskFilingPage::canAccess())->toBeFalse()
        ->and([$who($this->clerk), $who($this->regionClerk), $who($this->officer)])->toBe([true, true, false])
        ->and(DeskFilingPage::getNavigationLabel())->toBe('File at the desk');

    StaffSession::start(session()->driver());
    $this->actingAs($this->clerk)->get('/desk')->assertOk()
        ->assertSee('File at the desk')->assertSee('The receipt goes only by text to the phone the citizen gives')
        ->assertDontSee('Your last filing');
});

it('refuses the page over HTTP to a case officer', function () {
    DB::statement('SET ROLE gms_staff');
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/desk')->assertForbidden();
});

it('offers the desks the clerk\'s scope covers, active ones only', function () {
    DB::statement('SET ROLE gms_staff');

    expect(app(DeskOffices::class)->for($this->clerk))->toBe([$this->officeA => 'OFF-DFP-A · Synthetic Office Dfp A'])
        ->and(app(DeskOffices::class)->for($this->regionClerk))->toBe([
            $this->officeA => 'OFF-DFP-A · Synthetic Office Dfp A', $this->officeB => 'OFF-DFP-B · Synthetic Office Dfp B',
        ])
        ->and(app(DeskOffices::class)->for($this->officer))->toBe([]);

    $this->actingAs($this->clerk);
    Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['office_id' => $this->officeB]))
        ->assertHasActionErrors(['office_id' => 'in']);
    expect(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0);
});

it('files the case, sends the receipt only by text, and never holds the receipt', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    $page = Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm())->assertHasNoActionErrors();

    DB::statement('RESET ROLE');
    $case = DB::selectOne('SELECT id, reference, channel, locale, identity_mode, description_language, incident_date::text AS incident FROM cases.cases');
    DB::statement('SET ROLE gms_staff');
    expect($case)->toMatchArray(['channel' => 'assisted', 'locale' => 'om', 'identity_mode' => 'anonymous',
        'description_language' => 'om', 'incident' => '2026-11-20'])
        ->and(dfpNotices())->toBe(["Filed Case {$case->reference} is filed."])
        ->and($page->get('filedReference'))->toBe($case->reference)
        ->and($page->get('filedWithPhone'))->toBeTrue();
    $page->assertSee("Case {$case->reference}")->assertSee('The receipt is being sent by text to the citizen')
        ->assertSeeHtml('wire:poll.10s');

    $sent = dfpSend();
    expect($sent)->toHaveCount(1)->and($sent[0]->to)->toBe('+251911223344');
    preg_match('/[0-9A-Z]{4}(?:-[0-9A-Z]{4})+/', $sent[0]->text, $found);
    $receipt = $found[0] ?? '';
    expect($receipt)->not->toBe('');

    $page->call('$refresh')->assertSee('The receipt was sent by text.')->assertDontSeeHtml('wire:poll.10s');
    expect($page->html())->not->toContain($receipt)->not->toContain(str_replace('-', '', $receipt))
        ->and(json_encode($page->snapshot, JSON_THROW_ON_ERROR))->not->toContain($receipt)->not->toContain('492107')->not->toContain('911223344');
});

it('warns without a phone, and tells the clerk when the text could not be sent', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    $page = Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['phone' => '   ', 'phone_again' => '']))->assertHasNoActionErrors();
    $page->assertSee('No phone was given, so nothing carries the receipt.')->assertDontSeeHtml('wire:poll.10s');

    $page->callAction('file', data: dfpForm(['channel' => 'paper', 'description' => 'Synthetic paper form about a road permit that never came.']))
        ->assertHasNoActionErrors()->assertSee('The receipt is being sent by text');
    $paper = (string) $page->get('filedCaseId');

    DB::statement('RESET ROLE');
    expect(DB::scalar('SELECT channel FROM cases.cases WHERE id = ?', [$paper]))->toBe('paper');
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update('UPDATE messaging.receipt_copies SET given_up_at = clock_timestamp(), wrapped_dek = NULL, contact_enc = NULL, receipt_enc = NULL WHERE case_id = ?', [$paper]);
    DB::statement('SET LOCAL session_replication_role = origin');
    DB::statement('SET ROLE gms_staff');

    $page->call('$refresh')->assertSee('The receipt text could not be sent.')->assertDontSeeHtml('wire:poll.10s');

    DB::statement('RESET ROLE');
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE intake.assisted_intakes SET recorded_at = recorded_at - interval '2 days' WHERE case_id = ?", [$paper]);
    DB::statement('SET LOCAL session_replication_role = origin');
    DB::statement('SET ROLE gms_staff');

    $page->call('$refresh')->assertSee('Whether the receipt text went is no longer shown.');
});

it('files a confidential case, sealed', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->regionClerk);

    Livewire::test(DeskFilingPage::class)
        ->mountAction('file')->fillForm(['identity' => 'confidential'])
        ->assertFormFieldVisible('name')->assertFormFieldVisible('represented_person')->assertFormFieldHidden('contact')
        ->fillForm(['contact_channel' => 'sms'])->assertFormFieldVisible('contact');
    Livewire::test(DeskFilingPage::class)->mountAction('file')->assertFormFieldHidden('name');

    Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['identity' => 'confidential']))
        ->assertHasActionErrors(['name' => 'required']);
    Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['identity' => 'confidential', 'name' => 'Synthetic Filer Dfp', 'contact_channel' => 'sms']))
        ->assertHasActionErrors(['contact' => 'required']);

    // a contact is optional: without one, only the name is sealed
    Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm(['identity' => 'confidential', 'name' => 'Synthetic Filer Dfp']))
        ->assertHasNoActionErrors();
    DB::statement('RESET ROLE');
    expect(DB::scalar("SELECT count(*) FROM cases.cases WHERE identity_mode = 'confidential' AND filed_by = 'self'"))->toBe(1);
    DB::statement('SET ROLE gms_staff');

    Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm([
        'office_id' => $this->officeB, 'identity' => 'confidential', 'name' => 'Synthetic Filer Dfp',
        'represented_person' => 'Synthetic Elder Dfp', 'contact_channel' => 'sms', 'contact' => '0911 00 00 01',
    ]))->assertHasNoActionErrors();

    DB::statement('RESET ROLE');
    $case = DB::selectOne("SELECT id, identity_mode, filed_by FROM cases.cases WHERE filed_by = 'representative'");
    expect([$case->identity_mode, $case->filed_by])->toBe(['confidential', 'representative'])
        ->and(DB::scalar("SELECT count(*) FROM identity.vault_entries WHERE case_id = ? AND name_enc NOT LIKE '%Synthetic%'", [$case->id]))->toBe(1)
        ->and(DB::scalar('SELECT office_id FROM intake.assisted_intakes WHERE case_id = ?', [$case->id]))->toBe($this->officeB);
});

it('checks the form, and files nothing on a refusal', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);
    $file = fn (array $overrides) => Livewire::test(DeskFilingPage::class)->callAction('file', data: dfpForm($overrides));

    $file(['office_id' => null])->assertHasActionErrors(['office_id' => 'required']);
    $file(['free_notice' => false])->assertHasActionErrors(['free_notice' => 'accepted']);
    $file(['phone_again' => '0911 22 33 45'])->assertHasActionErrors(['phone_again' => 'same']);
    $file(['phone_again' => ''])->assertHasActionErrors(['phone_again' => 'required']);
    $file(['pin_again' => '492108'])->assertHasActionErrors(['pin_again' => 'same']);
    $file(['pin' => '49210', 'pin_again' => '49210'])->assertHasActionErrors(['pin' => 'min']);
    $file(['description' => ''])->assertHasActionErrors(['description' => 'required']);
    $file(['incident_date' => '2999-01-01'])->assertHasActionErrors(['incident_date']);
    dfpNotices();

    $file(['pin' => '123456', 'pin_again' => '123456'])->assertHasNoActionErrors()->assertSet('filedCaseId', null);
    expect(dfpNotices())->toBe(['Not filed The PIN must be 6 to 64 characters, and not a simple run or repeat.']);

    $file(['phone' => '0811 22 33 44', 'phone_again' => '0811 22 33 44'])->assertSet('filedCaseId', null);
    expect(dfpNotices())->toBe(['Not filed Not an Ethiopian mobile number.']);

    // a desk outside the clerk's scope, past the form's own check
    $page = new DeskFilingPage;
    expect(fn () => (fn () => $this->file(Action::make('file'), dfpForm(['office_id' => test()->officeB])))->call($page))->toThrow(Halt::class)
        ->and(dfpNotices())->toBe(['Not filed You may not file at that desk now.']);

    DB::statement('RESET ROLE');
    expect(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0);
});
