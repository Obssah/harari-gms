<?php

use App\Actions\Audit\BreachRegister;
use App\Filament\Admin\Pages\BreachRegisterPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C21 breach register page (issue #558; issue #305; DPIA §9; Q113),
| over BreachRegister. Synthetic staff and synthetic breach descriptions;
| fixtures by the test superuser; the site itself as gms_staff.
*/

const BRP_SUMMARY = 'Synthetic: a staff laptop with an export was reported stolen.';

function brpStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-brp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$user->id, $role, test()->granter, test()->approver],
    );

    return $user->refresh();
}

/** @return list<string> the titles and bodies of the notices sent since the last call */
function brpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/**
 * $hours ago, as the picker gives it: Addis Ababa time, to the minute.
 * Counted from the time the test started, so two calls give the same
 * time even when a minute turns between them.
 */
function brpAgo(float $hours): string
{
    return test()->brpNow->subMinutes((int) round($hours * 60))->startOfMinute()->format('Y-m-d H:i:s');
}

/** A breach recorded by the DPO $hours ago, as the site does. */
function brpRecord(float $hours, array $classes = ['identity_contact'], ?int $records = 120, bool $unintelligible = false, string $summary = BRP_SUMMARY): string
{
    return app(BreachRegister::class)->record(
        test()->dpo, CarbonImmutable::parse(brpAgo($hours), EthiopianCalendar::timezone()), $summary, $classes, $records, $unintelligible,
    );
}

/** The register's entry $id, as the auditor reads it. */
function brpEntry(string $id): array
{
    return array_values(array_filter(app(BreachRegister::class)->list(test()->auditor), fn (array $r): bool => $r['id'] === $id))[0];
}

beforeEach(function () {
    $this->brpNow = CarbonImmutable::now(EthiopianCalendar::timezone());
    $this->granter = $this->staff('Granter Brp');
    $this->approver = $this->staff('Approver Brp');
    $this->dpo = brpStaff('dpo.brp@gms.invalid', 'dpo');
    $this->auditor = brpStaff('auditor.brp@gms.invalid', 'auditor');
    $this->admin = brpStaff('admin.brp@gms.invalid', 'administrator');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for the auditor and the DPO only', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return BreachRegisterPage::canAccess();
    })->call($this);

    expect([$who($this->dpo), $who($this->auditor), $who($this->admin)])->toBe([true, true, false])
        ->and(BreachRegisterPage::getNavigationLabel())->toBe('Breach register');

    StaffSession::start(session()->driver());
    $this->actingAs($this->auditor)->get('/admin/breaches')->assertOk()
        ->assertSee('Breach register')->assertSee('within 72 hours')->assertSee('No breach recorded.');
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/breaches')->assertForbidden();
});

it('lists each entry, open ones first, with its notices and whether the ECA notice is late', function () {
    $late = brpRecord(80, ['case_data', 'evidence'], null, false, 'Synthetic: case files were sent to the wrong office.');
    $due = brpRecord(10, ['vault', 'vault_contact', 'backups'], 4, true);
    $told = brpRecord(100);
    app(BreachRegister::class)->regulatorNotified($this->dpo, $told, CarbonImmutable::parse(brpAgo(20), EthiopianCalendar::timezone()), 'ECA-SYN-0001');
    app(BreachRegister::class)->subjectsExempt($this->dpo, $told, 'Synthetic: the contacts were encrypted and the key was not taken.');
    app(BreachRegister::class)->close($this->dpo, $told);
    $onTime = brpRecord(30, ['identity_contact'], 1);
    app(BreachRegister::class)->regulatorNotified($this->dpo, $onTime, CarbonImmutable::parse(brpAgo(5), EthiopianCalendar::timezone()), 'ECA-SYN-0002');
    app(BreachRegister::class)->subjectsNotified($this->dpo, $onTime, CarbonImmutable::parse(brpAgo(4), EthiopianCalendar::timezone()));

    $this->actingAs($this->auditor);
    $page = Livewire::test(BreachRegisterPage::class);
    $rows = $page->instance()->rows();
    $time = fn (string $at): string => CarbonImmutable::parse($at)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i');
    $recordedAt = $time((string) brpEntry($late)['recorded_at']);

    expect(array_keys($rows))->toBe([$due, $onTime, $late, $told])
        ->and($rows[$late])->toMatchArray([
            'aware' => substr(brpAgo(80), 0, 16), 'summary' => 'Synthetic: case files were sent to the wrong office.',
            'kinds' => 'Case content, Evidence files', 'records_affected' => null, 'readable' => 'Yes',
            'recorded' => "{$recordedAt} by Staff dpo.brp@gms.invalid",
            'regulator' => 'Overdue since '.substr(brpAgo(8), 0, 16), 'subjects' => 'Not yet', 'state' => 'Open',
        ])
        ->and($rows[$due])->toMatchArray([
            'kinds' => 'Sealed identities (vault), Sealed contact details (vault), Backups', 'records_affected' => 4,
            'readable' => 'No, unreadable to whoever got it', 'regulator' => 'Due by '.substr(brpAgo(-62), 0, 16),
        ])
        ->and($rows[$told])->toMatchArray([
            'regulator' => 'Told '.substr(brpAgo(20), 0, 16).', late; reference ECA-SYN-0001',
            'subjects' => 'Not told: Synthetic: the contacts were encrypted and the key was not taken.',
            'state' => 'Closed '.$time((string) brpEntry($told)['closed_at']),
        ])
        ->and($rows[$onTime])->toMatchArray([
            'kinds' => 'Filer identity and contact details',
            'regulator' => 'Told '.substr(brpAgo(5), 0, 16).'; reference ECA-SYN-0002',
            'subjects' => 'Told '.substr(brpAgo(4), 0, 16),
        ]);

    $table = $page->instance()->getTable();
    $columns = ['aware', 'summary', 'kinds', 'records_affected', 'readable', 'regulator', 'subjects', 'state', 'recorded'];
    expect(array_map(fn (string $column): mixed => $table->getColumn($column)?->getLabel(), $columns))->toBe([
        'Known since', 'What happened', 'Data', 'Records affected', 'Readable', 'ECA notice', 'Data subjects', 'Status', 'Recorded',
    ])
        ->and($table->getColumn('records_affected')?->getPlaceholder())->toBe('Not known');

    $page->assertSee('Synthetic: case files were sent to the wrong office.')->assertSee('ECA-SYN-0002')->assertSee('Not known')
        ->assertActionHidden('record')
        ->assertTableActionHidden('regulator_notified', $late)->assertTableActionHidden('close', $late);
});

it('lets the DPO record a breach, and says why when it cannot', function () {
    $this->actingAs($this->dpo);

    Livewire::test(BreachRegisterPage::class)
        ->assertSee('No breach recorded.')
        ->callAction('record', data: [
            'aware_at' => brpAgo(2), 'summary' => BRP_SUMMARY, 'data_classes' => ['identity_contact', 'evidence'],
            'records_affected' => '35', 'unintelligible' => false,
        ])
        ->assertHasNoActionErrors()->assertSee(BRP_SUMMARY)->assertDontSee('No breach recorded.');
    expect(brpNotices())->toBe(['Saved']);

    $entry = app(BreachRegister::class)->list($this->dpo)[0];
    expect($entry)->toMatchArray([
        'summary' => BRP_SUMMARY, 'data_classes' => ['identity_contact', 'evidence'], 'records_affected' => 35, 'unintelligible' => false,
    ])
        ->and(CarbonImmutable::parse($entry['aware_at'])->equalTo(CarbonImmutable::parse(brpAgo(2), EthiopianCalendar::timezone())))->toBeTrue();

    Livewire::test(BreachRegisterPage::class)
        ->callAction('record', data: ['aware_at' => brpAgo(1), 'summary' => 'Synthetic: backups were readable.', 'data_classes' => ['backups'], 'unintelligible' => true]);
    expect(brpNotices())->toBe(['Saved'])
        ->and(app(BreachRegister::class)->list($this->dpo)[0])->toMatchArray(['records_affected' => null, 'unintelligible' => true]);

    Livewire::test(BreachRegisterPage::class)
        ->callAction('record', data: ['aware_at' => brpAgo(-2), 'summary' => BRP_SUMMARY, 'data_classes' => ['vault']]);
    expect(brpNotices())->toBe(['Not changed A breach or notice cannot be dated in the future.']);
    Livewire::test(BreachRegisterPage::class)
        ->callAction('record', data: ['aware_at' => brpAgo(1), 'summary' => BRP_SUMMARY, 'data_classes' => ['case_data'], 'unintelligible' => true]);
    expect(brpNotices()[0])->toStartWith('Not changed The entry is incomplete or inconsistent');
    Livewire::test(BreachRegisterPage::class)
        ->callAction('record', data: ['aware_at' => '', 'summary' => 'short', 'data_classes' => [], 'records_affected' => '-1'])
        ->assertHasActionErrors(['aware_at' => 'required', 'summary' => 'min', 'data_classes' => 'required', 'records_affected' => 'min']);

    expect(app(BreachRegister::class)->list($this->dpo))->toHaveCount(2);
});

it('lets the DPO record the notices and close the entry, each in turn', function () {
    $id = brpRecord(10);
    $this->actingAs($this->dpo);

    $page = Livewire::test(BreachRegisterPage::class)
        ->assertActionVisible('record')
        ->assertTableActionVisible('regulator_notified', $id)->assertTableActionVisible('subjects_notified', $id)
        ->assertTableActionVisible('subjects_exempt', $id)->assertTableActionVisible('close', $id);

    $page->callTableAction('close', $id);
    expect(brpNotices())->toBe(['Not changed The regulator and the data subjects must be dealt with before the breach is closed.']);

    Livewire::test(BreachRegisterPage::class)
        ->callTableAction('regulator_notified', $id, ['at' => brpAgo(3), 'reference' => 'ECA-SYN-0003'])
        ->assertHasNoTableActionErrors()->assertSee('ECA-SYN-0003')
        ->assertTableActionHidden('regulator_notified', $id);
    expect(brpNotices())->toBe(['Saved'])
        ->and(brpEntry($id)['regulator_reference'])->toBe('ECA-SYN-0003')
        ->and(CarbonImmutable::parse((string) brpEntry($id)['regulator_notified_at'])->equalTo(CarbonImmutable::parse(brpAgo(3), EthiopianCalendar::timezone())))->toBeTrue();

    Livewire::test(BreachRegisterPage::class)
        ->callTableAction('subjects_notified', $id, ['at' => brpAgo(-1)]);
    expect(brpNotices())->toBe(['Not changed A breach or notice cannot be dated in the future.']);
    Livewire::test(BreachRegisterPage::class)
        ->callTableAction('subjects_notified', $id, ['at' => brpAgo(2)])
        ->assertTableActionHidden('subjects_notified', $id)->assertTableActionHidden('subjects_exempt', $id);
    expect(brpNotices())->toBe(['Saved'])
        ->and(CarbonImmutable::parse((string) brpEntry($id)['subjects_notified_at'])->equalTo(CarbonImmutable::parse(brpAgo(2), EthiopianCalendar::timezone())))->toBeTrue();

    Livewire::test(BreachRegisterPage::class)
        ->callTableAction('close', $id)
        ->assertTableActionHidden('close', $id)->assertSee('Closed ');
    expect(brpNotices())->toBe(['Saved'])
        ->and(brpEntry($id)['closed_at'])->not->toBeNull();
});

it('records an exemption instead of telling the data subjects', function () {
    $id = brpRecord(10, ['vault'], 2, true);
    $this->actingAs($this->dpo);

    Livewire::test(BreachRegisterPage::class)
        ->callTableAction('subjects_exempt', $id, ['exemption' => 'short'])
        ->assertHasTableActionErrors(['exemption' => 'min']);
    Livewire::test(BreachRegisterPage::class)
        ->callTableAction('subjects_exempt', $id, ['exemption' => 'Synthetic: the vault rows were encrypted.'])
        ->assertHasNoTableActionErrors()->assertSee('Not told: Synthetic: the vault rows were encrypted.')
        ->assertTableActionHidden('subjects_notified', $id)->assertTableActionVisible('regulator_notified', $id);
    expect(brpNotices())->toBe(['Saved'])
        ->and(brpEntry($id)['subjects_exemption'])->toBe('Synthetic: the vault rows were encrypted.');
});

it('offers no change once the DPO\'s role has ended, while the page is open', function () {
    $id = brpRecord(10);
    $this->actingAs($this->dpo);
    $page = Livewire::test(BreachRegisterPage::class)->assertTableActionVisible('regulator_notified', $id);

    DB::statement('RESET ROLE');
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->dpo->id]);
    DB::statement('SET ROLE gms_staff');

    $page->assertActionHidden('record')->assertTableActionHidden('regulator_notified', $id)->assertTableActionHidden('close', $id);
    expect(brpEntry($id)['regulator_notified_at'])->toBeNull();
});
