<?php

use App\Actions\Intake\DeskDisplays;
use App\Actions\Messaging\SendReceiptCopies;
use App\Adapters\NoticeGateway\FakeNoticeGateway;
use App\Filament\Pages\DeskFilingPage;
use App\Models\StaffUser;
use App\Support\Crypto\DisplaySeal;
use App\Support\Messaging\NoticeGateways;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The citizen display on the C14 desk filing page, part d (issue #623;
| ADR-0030, proposed; Q184). Synthetic staff, offices, displays and
| complaints. The site runs as gms_staff; the displays are enrolled and
| their receipts taken as the test superuser. The receipt is read only from
| the fake SMS gateway and from the display's own opening of the sealed
| receipt, to check that the page never holds it.
*/

/** A staff member who can sign in, with $role across the region, or in $office, in force since 2020. */
function dfdStaff(string $email, string $role, ?string $office = null): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-dfd';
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

function dfdPoint(string $office, bool $active = true): string
{
    return (string) DB::scalar(
        "INSERT INTO directory.walk_in_points (office_id, days, opens, closes, active) VALUES (?, '{1,2,3,4,5}', '08:30', '17:00', ?) RETURNING id",
        [$office, $active],
    );
}

/**
 * A display of the walk-in point, enrolled as its browser would be unless
 * $state says otherwise ('waiting' for enrolment, or 'retired').
 *
 * @return array{id: string, key: OpenSSLAsymmetricKey, token: string}
 */
function dfdDisplay(string $point, string $name, string $state = 'enrolled'): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if ($key === false) {
        throw new RuntimeException('No key pair.');
    }
    $token = bin2hex(random_bytes(32));
    $id = (string) DB::scalar(
        "INSERT INTO intake.desk_displays (walk_in_point_id, name, registered_by, code_sha256, code_expires_at, public_key, token_sha256, enrolled_at, retired_by, retired_at)
         VALUES (?, ?, ?, decode(?, 'hex'), clock_timestamp() + interval '10 minutes', decode(?, 'hex'), decode(?, 'hex'), ?, ?, ?)
         RETURNING id",
        [
            $point, $name, test()->granter,
            $state === 'waiting' ? hash('sha256', $token.'code') : null,
            $state === 'waiting' ? null : bin2hex(DisplaySeal::point($key)),
            $state === 'enrolled' ? hash('sha256', $token) : null,
            $state === 'waiting' ? null : now(),
            $state === 'retired' ? test()->granter : null,
            $state === 'retired' ? now() : null,
        ],
    );

    return ['id' => $id, 'key' => $key, 'token' => $token];
}

/** Takes the display's waiting receipt as the citizen site does, and opens it as its browser does; null when none waits. */
function dfdTakeAndOpen(array $display): ?string
{
    DB::statement('RESET ROLE');
    try {
        $taken = DB::selectOne(
            "SELECT id, display_id, encode(ephemeral_key, 'hex') AS ephemeral_key, encode(nonce, 'hex') AS nonce, encode(ciphertext, 'hex') AS ciphertext
             FROM citizen.take_display_receipt(decode(?, 'hex'))",
            [hash('sha256', $display['token'])],
        );
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
    if ($taken === null) {
        return null;
    }

    $ephemeral = (string) hex2bin($taken->ephemeral_key);
    $peer = openssl_pkey_get_public(DisplaySeal::pem($ephemeral));
    $secret = openssl_pkey_derive($peer, $display['key'], 32);
    $aes = hash_hkdf('sha256', (string) $secret, 32, DisplaySeal::info($taken->display_id, $taken->id), $ephemeral);
    $sealed = (string) hex2bin($taken->ciphertext);
    $plain = openssl_decrypt(substr($sealed, 0, -16), 'aes-256-gcm', $aes, OPENSSL_RAW_DATA, (string) hex2bin($taken->nonce), substr($sealed, -16), $taken->id);

    return $plain === false ? null : $plain;
}

/** Runs the receipt sender once, as the worker would; returns the receipt the text carried. */
function dfdTextedReceipt(): string
{
    DB::statement('RESET ROLE');
    try {
        app(SendReceiptCopies::class)->handle('sms');
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
    $gateway = app(NoticeGateways::class)->for('sms');
    $sent = $gateway instanceof FakeNoticeGateway ? $gateway->sent : [];
    preg_match('/[0-9A-Z]{4}(?:-[0-9A-Z]{4})+-[0-9A-Z*~$=]/', $sent[0]->text ?? '', $found);

    return $found[0] ?? '';
}

/** @param array<string, mixed> $overrides */
function dfdForm(array $overrides = []): array
{
    return array_merge([
        'office_id' => test()->officeA,
        'channel' => 'assisted',
        'free_notice' => true,
        'locale' => 'om',
        'description' => 'Synthetic complaint taken at the desk: the receipt goes to the citizen display.',
        'description_language' => 'om',
        'identity' => 'anonymous',
        'phone' => '0911 22 33 44',
        'phone_again' => '0911 22 33 44',
        'pin' => '492107',
        'pin_again' => '492107',
    ], $overrides);
}

beforeEach(function () {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['sms', 'email'],
    ]);
    $this->granter = $this->staff('Granter Dfd');
    $this->approver = $this->staff('Approver Dfd');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DFD-A', 'Synthetic Office Dfd A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DFD-B', 'Synthetic Office Dfd B') RETURNING id");
    $this->clerk = dfdStaff('clerk.dfd@gms.invalid', 'intake_clerk', $this->officeA);
    $this->regionClerk = dfdStaff('region-clerk.dfd@gms.invalid', 'intake_clerk');
    $this->officer = dfdStaff('officer.dfd@gms.invalid', 'case_officer');

    $pointA = dfdPoint($this->officeA);
    $this->left = dfdDisplay($pointA, 'Desk 1, left');
    $this->right = dfdDisplay($pointA, 'Desk 2, right');
    dfdDisplay($pointA, 'Desk 3, not enrolled', 'waiting');
    dfdDisplay($pointA, 'Desk 4, retired', 'retired');
    $this->officeD = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DFD-D', 'Synthetic Office Dfd D') RETURNING id");
    dfdDisplay(dfdPoint($this->officeD, false), 'Closed point display');
    $this->other = dfdDisplay(dfdPoint($this->officeB), 'Office B display');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers the enrolled displays of the desk\'s active walk-in points, to an intake clerk whose scope covers it', function () {
    DB::statement('SET ROLE gms_staff');
    $displays = app(DeskDisplays::class);

    expect($displays->forOffice($this->clerk, $this->officeA))->toBe([$this->left['id'] => 'Desk 1, left', $this->right['id'] => 'Desk 2, right'])
        ->and($displays->forOffice($this->clerk, $this->officeB))->toBe([])
        ->and($displays->forOffice($this->regionClerk, $this->officeB))->toBe([$this->other['id'] => 'Office B display'])
        ->and($displays->forOffice($this->regionClerk, $this->officeD))->toBe([])
        ->and($displays->forOffice($this->officer, $this->officeA))->toBe([])
        ->and($displays->forOffice($this->clerk, 'not-a-uuid'))->toBe([]);

    DB::statement('RESET ROLE');
    DB::update('UPDATE directory.offices SET active = false WHERE id = ?', [$this->officeA]);
    DB::statement('SET ROLE gms_staff');
    expect($displays->forOffice($this->clerk, $this->officeA))->toBe([]);
});

it('shows the receipt on the chosen display only, and never holds it', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    $page = Livewire::test(DeskFilingPage::class)
        ->callAction('file', data: dfdForm(['display_id' => $this->right['id']]))->assertHasNoActionErrors();

    expect($page->get('filedDisplay'))->toBe('Desk 2, right')->and($page->get('displayFailed'))->toBeFalse();
    $page->assertSee('The receipt is waiting for the display Desk 2, right.')->assertSeeHtml('data-display-state')->assertSeeHtml('wire:poll.10s');

    $texted = dfdTextedReceipt();
    expect($texted)->not->toBe('')
        ->and(dfdTakeAndOpen($this->left))->toBeNull()
        ->and(dfdTakeAndOpen($this->right))->toBe(json_encode(['receipt' => $texted], JSON_THROW_ON_ERROR))
        ->and(dfdTakeAndOpen($this->right))->toBeNull();

    $page->call('$refresh')->assertSee('The display Desk 2, right showed the receipt.')->assertDontSeeHtml('wire:poll.10s');
    expect($page->html())->not->toContain($texted)->not->toContain(str_replace('-', '', $texted))
        ->and(json_encode($page->snapshot, JSON_THROW_ON_ERROR))->not->toContain($texted)->not->toContain('492107');

    DB::statement('RESET ROLE');
    $audit = DB::select("SELECT subject FROM audit.events WHERE action = 'receipt_display.sealed'");
    expect($audit)->toHaveCount(1)->and($audit[0]->subject)->toBe('intake.desk_displays:'.$this->right['id']);
});

it('files without a display when none is chosen, and refuses a display the desk does not have', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    $page = Livewire::test(DeskFilingPage::class)
        ->callAction('file', data: dfdForm(['display_id' => $this->right['id']]))->assertHasNoActionErrors();
    expect($page->get('filedDisplay'))->toBe('Desk 2, right');

    // the next filing on the same page, without a display, forgets the last one's
    $page->callAction('file', data: dfdForm())->assertHasNoActionErrors();
    expect($page->get('filedDisplay'))->toBeNull()->and($page->get('displayFailed'))->toBeFalse();
    $page->assertDontSeeHtml('data-display-state');

    Livewire::test(DeskFilingPage::class)
        ->callAction('file', data: dfdForm(['display_id' => $this->other['id']]))->assertHasActionErrors(['display_id']);

    DB::statement('RESET ROLE');
    expect(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(2)
        ->and(DB::scalar('SELECT count(*) FROM intake.display_receipts'))->toBe(1);
});

it('offers the display field only for a desk that has displays, and clears the choice when the desk changes', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->regionClerk);

    Livewire::test(DeskFilingPage::class)->mountAction('file')
        ->assertFormFieldHidden('display_id')
        ->fillForm(['office_id' => $this->officeD])->assertFormFieldHidden('display_id')
        ->fillForm(['office_id' => $this->officeA])->assertFormFieldVisible('display_id')
        ->fillForm(['display_id' => $this->left['id']])->assertActionDataSet(['display_id' => $this->left['id']])
        ->fillForm(['office_id' => $this->officeB])->assertActionDataSet(['display_id' => null])->assertFormFieldVisible('display_id');
});

it('keeps the filing, and says so, when the receipt cannot be sealed to the display', function () {
    DB::statement(<<<'SQL'
        CREATE FUNCTION pg_temp.dfd_refuse() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN RAISE EXCEPTION 'synthetic refusal' USING ERRCODE = 'insufficient_privilege'; END $$
        SQL);
    DB::statement('CREATE TRIGGER dfd_refuse BEFORE INSERT ON intake.display_receipts FOR EACH ROW EXECUTE FUNCTION pg_temp.dfd_refuse()');
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    $page = Livewire::test(DeskFilingPage::class)
        ->callAction('file', data: dfdForm(['display_id' => $this->left['id']]))->assertHasNoActionErrors();

    expect($page->get('filedReference'))->not->toBeNull()->and($page->get('displayFailed'))->toBeTrue();
    $page->assertSee('The receipt could not be sent to the display Desk 1, left.')
        ->assertSee('The receipt is being sent by text to the citizen');
    expect(dfdTextedReceipt())->not->toBe('');

    // once the display takes receipts again, the next filing on the page says nothing of the failure
    DB::statement('RESET ROLE');
    DB::statement('DROP TRIGGER dfd_refuse ON intake.display_receipts');
    DB::statement('SET ROLE gms_staff');
    $page->callAction('file', data: dfdForm(['display_id' => $this->left['id']]))->assertHasNoActionErrors();
    expect($page->get('displayFailed'))->toBeFalse();
    $page->assertSee('The receipt is waiting for the display Desk 1, left.')->assertDontSee('could not be sent to the display');
});

it('tells the clerk when the display did not take the receipt in time', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    $page = Livewire::test(DeskFilingPage::class)
        ->callAction('file', data: dfdForm(['phone' => '', 'phone_again' => '', 'display_id' => $this->left['id']]))->assertHasNoActionErrors();
    $page->assertSee('No phone was given')->assertSee('The receipt is waiting for the display Desk 1, left.')->assertSeeHtml('wire:poll.10s');

    DB::statement('RESET ROLE');
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE intake.display_receipts SET sealed_at = sealed_at - interval '11 minutes', expires_at = expires_at - interval '11 minutes'");
    DB::statement('SET LOCAL session_replication_role = origin');
    DB::statement('SET ROLE gms_staff');

    $page->call('$refresh')->assertSee('The display Desk 1, left did not show the receipt in time')->assertDontSeeHtml('wire:poll.10s');
});
