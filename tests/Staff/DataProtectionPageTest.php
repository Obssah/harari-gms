<?php

use App\Actions\Audit\BreachRegister;
use App\Actions\Audit\SubjectRequests;
use App\Filament\Admin\Pages\BreachRegisterPage;
use App\Filament\Admin\Pages\DataProtectionPage;
use App\Filament\Admin\Pages\DeletionCertificatesPage;
use App\Filament\Admin\Pages\LegalHoldsPage;
use App\Filament\Admin\Pages\SubjectRequestsPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C21 data protection page (issue #1222): the four registers on one
| page, a tab each with its count, and the last deletion run, for the
| auditor and the DPO. Read only; the four register pages keep their
| actions. Synthetic staff, cases, requests, holds, certificates and
| breaches; fixtures by the test superuser and the DPO; the site as
| gms_staff.
*/

function dppStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-dpp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
        [$user->id, $role, test()->granter, test()->approver],
    );

    return $user->refresh();
}

/** Runs $call as the test superuser, then goes back to gms_staff. */
function dppAsOwner(Closure $call): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $call();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** A request the DPO recorded, received $days ago. */
function dppRequest(int $days, string $summary): string
{
    return app(SubjectRequests::class)->record(
        test()->dpo, CarbonImmutable::now(EthiopianCalendar::timezone())->subDays($days)->startOfMinute(), 'letter', 'case_filer',
        test()->case, null, ['access'], $summary,
    );
}

/** A breach the DPO recorded, known for $hours. */
function dppBreach(int $hours, string $summary): string
{
    return app(BreachRegister::class)->record(
        test()->dpo, CarbonImmutable::now(EthiopianCalendar::timezone())->subHours($hours)->startOfMinute(), $summary, ['identity_contact'], 3, false,
    );
}

/** A certificate as the retention run writes it, at $at; its hash does not match when $tampered. */
function dppCertificate(string $reference, string $at, bool $tampered = false): void
{
    dppAsOwner(fn () => DB::insert(
        "INSERT INTO audit.deletion_certificates (id, case_reference, retention_class, closed_month, deleted_at, items, hash)
         SELECT g.id, ?, 'standard', '2021-03-01', ?::timestamptz, '{}'::jsonb,
                CASE WHEN ? THEN sha256('tampered') ELSE sha256(convert_to(jsonb_build_object('id', g.id, 'case_reference', ?::text,
                  'retention_class', 'standard', 'closed_month', '2021-03-01'::date, 'items', '{}'::jsonb)::text, 'UTF8')) END
         FROM (SELECT gen_random_uuid() AS id) g",
        [$reference, $at, $tampered, $reference],
    ));
}

/** A legal hold on every case of the office, placed as the database would. */
function dppHold(): void
{
    dppAsOwner(fn () => DB::insert(
        "INSERT INTO audit.legal_holds (scope_kind, office_id, reason_code, reason, placed_by, place_step_up_grant_id) VALUES ('office', ?, 'litigation', 'Synthetic: kept for a court.', ?, gen_random_uuid())",
        [test()->office, test()->dpo->id],
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Dpp');
    $this->approver = $this->staff('Approver Dpp');
    $this->dpo = dppStaff('dpo.dpp@gms.invalid', 'dpo');
    $this->auditor = dppStaff('auditor.dpp@gms.invalid', 'auditor');
    $this->admin = dppStaff('admin.dpp@gms.invalid', 'administrator');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DPP', 'Synthetic office Dpp') RETURNING id");
    $this->case = $this->case('GMS-2026-122201', $this->office);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for the auditor and the DPO only, second in Assurance as in the prototype\'s menu', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return DataProtectionPage::canAccess();
    })->call($this);

    expect([$who($this->dpo), $who($this->auditor), $who($this->admin)])->toBe([true, true, false])
        ->and(DataProtectionPage::getNavigationLabel())->toBe('Data protection')
        ->and(DataProtectionPage::getNavigationGroup())->toBe('Assurance')
        ->and(DataProtectionPage::getNavigationSort())->toBe(2);

    StaffSession::start(session()->driver());
    $this->actingAs($this->auditor)->get('/admin/data-protection')->assertOk()
        ->assertSee('Data protection')->assertSee('Last deletion run')
        ->assertSeeInOrder(['Data-subject requests', 'Legal holds', 'Deletion certificates', 'Breach register']);
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());
    $this->actingAs($this->admin)->get('/admin/data-protection')->assertForbidden();
});

it('counts each register in its tab and lists the tab shown, read only, with the page that has the actions', function () {
    $late = dppRequest(40, 'Synthetic: a filer asks for their file, long ago.');
    dppRequest(2, 'Synthetic: a filer asks for their file.');
    $closed = dppRequest(3, 'Synthetic: answered already.');
    app(SubjectRequests::class)->close($this->dpo, $closed, 'fulfilled', 'Synthetic: the file was sent.');
    dppHold();
    dppCertificate('GMS-2019-000001', now()->subDays(3)->toIso8601String());
    dppCertificate('GMS-2019-000002', now()->subDays(3)->toIso8601String(), tampered: true);
    dppBreach(80, 'Synthetic: a letter went to the wrong office.');
    dppBreach(5, 'Synthetic: a laptop was left on a bus.');

    $this->actingAs($this->auditor);
    $page = Livewire::test(DataProtectionPage::class);
    $tabs = collect($page->instance()->overview()['tabs'])->keyBy('key');

    expect($tabs->map(fn (array $tab): array => [$tab['count'], $tab['color'], $tab['active']])->all())->toBe([
        'requests' => [2, 'danger', true],
        'holds' => [1, 'info', false],
        'certificates' => [2, 'danger', false],
        'breaches' => [2, 'danger', false],
    ])
        ->and($tabs['requests']['note'])->toBe('2 open, 1 of them late.')
        ->and($tabs['holds']['note'])->toBe('1 in force.')
        ->and($tabs['certificates']['note'])->toBe('2 certificates, 1 of them changed since they were written.')
        ->and($tabs['breaches']['note'])->toBe('2 open, 1 of them with the ECA notice overdue.');

    // The rows are the register page's own, in its order and words.
    $requests = app(SubjectRequestsPage::class)->rows();
    $overview = $page->instance()->overview();
    expect($overview['columns'])->toBe(['received' => 'Received', 'rights_names' => 'Rights', 'concerns' => 'Case or staff account', 'due' => 'Due', 'state' => 'Status'])
        ->and(array_column($overview['rows'], 'cells'))->toBe(array_values(array_map(fn (array $row): array => [
            'received' => $row['received'], 'rights_names' => $row['rights_names'], 'concerns' => $row['concerns'], 'due' => $row['due'], 'state' => $row['state'],
        ], $requests)))
        ->and(array_column($overview['rows'], 'alert'))->toBe(array_values(array_map(fn (array $row): bool => $row['id'] === $late, $requests)))
        ->and($overview['page'])->toBe(['label' => 'Open Data-subject requests', 'url' => SubjectRequestsPage::getUrl()]);
    $page->assertSee('Open, late')->assertSee('GMS-2026-122201')->assertSee('Open Data-subject requests');

    $page->call('chooseTab', 'holds')->assertSet('tab', 'holds')
        ->assertSee('Every case of OFF-DPP · Synthetic office Dpp')->assertSee('In force')->assertSee('Open Legal holds');
    expect($page->instance()->overview()['page']['url'])->toBe(LegalHoldsPage::getUrl());

    $page->call('chooseTab', 'certificates')->assertSet('tab', 'certificates')
        ->assertSee('GMS-2019-000001')->assertSee('Does not match: the certificate was changed')->assertSee('Open Deletion certificates');
    expect(array_column($page->instance()->overview()['rows'], 'alert'))->toEqualCanonicalizing([true, false])
        ->and($page->instance()->overview()['page']['url'])->toBe(DeletionCertificatesPage::getUrl());

    $page->call('chooseTab', 'breaches')->assertSet('tab', 'breaches')
        ->assertSee('Synthetic: a letter went to the wrong office.')->assertSee('Open Breach register');
    expect($page->instance()->overview()['page']['url'])->toBe(BreachRegisterPage::getUrl());

    // Another name is not read; the tab stays.
    $page->call('chooseTab', 'audit')->assertSet('tab', 'breaches');
});

it('says when a register is empty, with the counts at nought', function () {
    $this->actingAs($this->dpo);
    $page = Livewire::test(DataProtectionPage::class);
    $overview = $page->instance()->overview();

    expect(array_column($overview['tabs'], 'count'))->toBe([0, 0, 0, 0])
        ->and(array_column($overview['tabs'], 'color'))->toBe(['gray', 'gray', 'gray', 'gray'])
        ->and($overview['rows'])->toBe([])
        ->and($overview['deletion'])->toBe(['at' => null, 'cases' => 0, 'changed' => 0, 'holds' => 0]);
    $page->assertSee('No data-subject request yet.')->assertSee('No case has been deleted yet.')->assertSee('0 legal holds in force');
    $page->call('chooseTab', 'breaches')->assertSee('No breach recorded.');
});

it('shows the last deletion run: when, the cases that day, whether their certificates match, the holds in force', function () {
    $addis = EthiopianCalendar::timezone();
    $newest = CarbonImmutable::now($addis)->subDays(2)->setTime(2, 10);
    dppCertificate('GMS-2019-000011', $newest->toIso8601String());
    dppCertificate('GMS-2019-000012', $newest->subMinutes(5)->toIso8601String());
    dppCertificate('GMS-2019-000013', $newest->subDay()->toIso8601String(), tampered: true);
    dppHold();
    dppHold();

    $this->actingAs($this->dpo);
    $page = Livewire::test(DataProtectionPage::class);
    expect($page->instance()->overview()['deletion'])->toBe(['at' => $newest->format('Y-m-d H:i'), 'cases' => 2, 'changed' => 0, 'holds' => 2]);
    $page->assertSee($newest->format('Y-m-d H:i').' · 2 cases reduced to a tombstone that day')
        ->assertSee('their certificates match')
        ->assertSee('2 legal holds in force');

    dppCertificate('GMS-2019-000014', $newest->addMinutes(3)->toIso8601String(), tampered: true);
    $page = Livewire::test(DataProtectionPage::class);
    expect($page->instance()->overview()['deletion'])->toBe(['at' => $newest->addMinutes(3)->format('Y-m-d H:i'), 'cases' => 3, 'changed' => 1, 'holds' => 2]);
    $page->assertSee('1 certificate no longer matches');

    expect(DataProtectionPage::lastDeletion([], 4))->toBe(['at' => null, 'cases' => 0, 'changed' => 0, 'holds' => 4]);
});

it('writes nothing: the page has no form and no action of its own', function () {
    $this->actingAs($this->dpo);
    $before = dppAsOwner(fn () => (int) DB::scalar('SELECT count(*) FROM audit.events'));
    Livewire::test(DataProtectionPage::class)->call('chooseTab', 'holds')->call('chooseTab', 'certificates');

    expect(dppAsOwner(fn () => (int) DB::scalar('SELECT count(*) FROM audit.events')))->toBe($before);
});
