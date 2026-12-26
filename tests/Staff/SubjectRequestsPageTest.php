<?php

use App\Actions\Audit\SubjectRequests;
use App\Filament\Admin\Pages\SubjectRequestsPage;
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
| The C21 register of data-subject requests (issue #560; issue #319;
| Q120; Q171), over SubjectRequests. Synthetic staff, cases and request
| summaries; fixtures by the test superuser; the site as gms_staff.
*/

const SJP_SUMMARY = 'Synthetic: the filer asks for a copy of everything held on the case.';

const SJP_NOTE = 'Synthetic: a copy of the case record was sent through the case messages.';

function sjpStaff(string $email, string $role): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-sjp';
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
function sjpNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => trim($n->getTitle().' '.$n->getBody()))->values()->all();
}

/** $days ago, as the picker gives it: Addis Ababa time, to the minute. */
function sjpAgo(int $days, int $hours = 0): string
{
    return CarbonImmutable::now(EthiopianCalendar::timezone())->subDays($days)->subHours($hours)->startOfMinute()->format('Y-m-d H:i:s');
}

/** The Addis Ababa date $days from today. */
function sjpDate(int $days): string
{
    return CarbonImmutable::now(EthiopianCalendar::timezone())->addDays($days)->toDateString();
}

/** A request recorded by the DPO, received $days ago, as the site does. */
function sjpRecord(int $days, string $kind = 'case_filer', ?string $case = null, ?string $staff = null, array $rights = ['access'], string $summary = SJP_SUMMARY): string
{
    return app(SubjectRequests::class)->record(
        test()->dpo, CarbonImmutable::parse(sjpAgo($days), EthiopianCalendar::timezone()), 'letter', $kind,
        $kind === 'case_filer' ? ($case ?? test()->case) : $case, $staff, $rights, $summary,
    );
}

/** The register's request $id, as the auditor reads it. */
function sjpEntry(string $id): array
{
    return array_values(array_filter(app(SubjectRequests::class)->list(test()->auditor), fn (array $r): bool => $r['id'] === $id))[0];
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Sjp');
    $this->approver = $this->staff('Approver Sjp');
    $this->dpo = sjpStaff('dpo.sjp@gms.invalid', 'dpo');
    $this->auditor = sjpStaff('auditor.sjp@gms.invalid', 'auditor');
    $this->admin = sjpStaff('admin.sjp@gms.invalid', 'administrator');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SJP', 'Synthetic office') RETURNING id");
    $this->case = $this->case('GMS-2026-560001', $this->office);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for the auditor and the DPO only', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return SubjectRequestsPage::canAccess();
    })->call($this);

    expect([$who($this->dpo), $who($this->auditor), $who($this->admin)])->toBe([true, true, false])
        ->and(SubjectRequestsPage::getNavigationLabel())->toBe('Data-subject requests');

    StaffSession::start(session()->driver());
    $this->actingAs($this->auditor)->get('/admin/subject-requests')->assertOk()
        ->assertSee('Data-subject requests')->assertSee('due 30 days after it was received')->assertSee('No data-subject request yet.');
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/subject-requests')->assertForbidden();
});

it('lists each request, open ones first and soonest due, with its due date, extension and outcome', function () {
    // The expectations below work the times out again: a stopped clock
    // keeps them in the same minute as the records (it failed once when
    // the test crossed a minute boundary).
    $this->freezeTime();
    $late = sjpRecord(40, rights: ['erasure', 'access']);
    $extended = sjpRecord(35, 'staff_member', null, $this->admin->id, ['rectification'], 'Synthetic: a staff member asks to correct their name.');
    app(SubjectRequests::class)->extend($this->dpo, $extended, CarbonImmutable::parse(sjpDate(10)), 'Synthetic: the paper file is in the archive.');
    $closed = sjpRecord(20, 'other', null, null, ['information']);
    app(SubjectRequests::class)->close($this->dpo, $closed, 'partly_fulfilled', SJP_NOTE);
    $official = sjpRecord(5, 'reported_official', $this->case, null, ['objection']);
    $open = sjpRecord(1, rights: ['objection', 'portability']);
    DB::statement('RESET ROLE');
    // As if the filer had made it on the citizen site (#325).
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update("UPDATE audit.data_subject_requests SET recorded_by = NULL, channel = 'site' WHERE id = ?", [$open]);
    DB::statement('SET LOCAL session_replication_role = origin');
    DB::statement('SET ROLE gms_staff');

    $this->actingAs($this->auditor);
    $page = Livewire::test(SubjectRequestsPage::class);
    $rows = $page->instance()->rows();
    $time = fn (string $at): string => CarbonImmutable::parse($at)->setTimezone(EthiopianCalendar::timezone())->format('Y-m-d H:i');
    $dueOn = fn (int $daysAgo): string => CarbonImmutable::now(EthiopianCalendar::timezone())->subDays($daysAgo)->addDays(30)->toDateString();

    expect(array_keys($rows))->toBe([$late, $extended, $official, $open, $closed])
        ->and($rows[$late])->toMatchArray([
            'received' => substr(sjpAgo(40), 0, 16), 'channel_name' => 'Letter', 'requester' => 'The filer of a case',
            'concerns' => 'GMS-2026-560001', 'rights_names' => 'Access, Erasure', 'summary' => SJP_SUMMARY,
            'due' => $dueOn(40), 'state' => 'Open, late', 'recorded' => 'Staff dpo.sjp@gms.invalid',
        ])
        ->and($rows[$extended])->toMatchArray([
            'requester' => 'A staff member', 'concerns' => 'Staff admin.sjp@gms.invalid', 'rights_names' => 'Correction',
            'due' => sjpDate(10).', extended from '.$dueOn(35).': Synthetic: the paper file is in the archive.', 'state' => 'Open',
        ])
        ->and($rows[$official])->toMatchArray([
            'channel_name' => 'Letter', 'requester' => 'A reported official', 'concerns' => 'GMS-2026-560001', 'rights_names' => 'Objection',
        ])
        ->and($rows[$open])->toMatchArray([
            'channel_name' => 'Citizen site', 'requester' => 'The filer of a case', 'rights_names' => 'Objection, Portability',
            'recorded' => 'The filer, on the citizen site',
        ])
        ->and($rows[$closed])->toMatchArray([
            'requester' => 'Someone else', 'concerns' => null, 'rights_names' => 'To be informed',
            'state' => 'Partly fulfilled '.$time((string) sjpEntry($closed)['closed_at']).': '.SJP_NOTE,
        ]);

    $table = $page->instance()->getTable();
    $columns = ['received', 'channel_name', 'requester', 'concerns', 'rights_names', 'summary', 'due', 'state', 'recorded'];
    expect(array_map(fn (string $column): mixed => $table->getColumn($column)?->getLabel(), $columns))->toBe([
        'Received', 'By', 'Who asked', 'Case or staff account', 'Rights', 'Summary', 'Due', 'Status', 'Recorded by',
    ])
        ->and($table->getColumn('concerns')?->getPlaceholder())->toBe('—');
    $color = fn (string $id): mixed => $table->getColumn('state')?->record($rows[$id])->getColor($rows[$id]['state']);
    expect([$color($late), $color($open), $color($closed)])->toBe(['danger', null, null]);

    $page->assertSee('GMS-2026-560001')->assertSee('Open, late')->assertSee('The filer, on the citizen site')
        ->assertActionHidden('record')->assertTableActionHidden('extend', $late)->assertTableActionHidden('close', $late);
});

it('lets the DPO record a request about a case by its reference, or about a staff member by email', function () {
    $this->actingAs($this->dpo);
    // Once, so a minute turning during the test cannot make the check below differ.
    $inPerson = sjpAgo(2);

    Livewire::test(SubjectRequestsPage::class)
        ->assertSee('No data-subject request yet.')
        ->callAction('record', data: [
            'received_at' => $inPerson, 'channel' => 'in_person', 'requester_kind' => 'case_filer',
            'case_reference' => ' gms-2026-560001 ', 'rights' => ['access', 'portability'], 'summary' => SJP_SUMMARY,
        ])
        ->assertHasNoActionErrors()->assertSee(SJP_SUMMARY)->assertDontSee('No data-subject request yet.');
    expect(sjpNotices())->toBe(['Saved']);

    Livewire::test(SubjectRequestsPage::class)
        ->callAction('record', data: [
            'received_at' => sjpAgo(1), 'channel' => 'email', 'requester_kind' => 'staff_member',
            'staff_email' => 'ADMIN.sjp@gms.invalid', 'rights' => ['rectification'], 'summary' => 'Synthetic: correct my name, please.',
        ]);
    expect(sjpNotices())->toBe(['Saved']);
    Livewire::test(SubjectRequestsPage::class)
        ->callAction('record', data: [
            'received_at' => sjpAgo(0, 1), 'channel' => 'phone', 'requester_kind' => 'other', 'rights' => ['information'], 'summary' => SJP_SUMMARY,
        ]);
    expect(sjpNotices())->toBe(['Saved']);

    $register = app(SubjectRequests::class)->list($this->dpo);
    $byChannel = array_column($register, null, 'channel');
    expect($byChannel['in_person'])->toMatchArray(['requester_kind' => 'case_filer', 'case_id' => $this->case, 'staff_user_id' => null, 'rights' => ['access', 'portability']])
        ->and(CarbonImmutable::parse($byChannel['in_person']['received_at'])->equalTo(CarbonImmutable::parse($inPerson, EthiopianCalendar::timezone())))->toBeTrue()
        ->and($byChannel['email'])->toMatchArray(['requester_kind' => 'staff_member', 'case_id' => null, 'staff_user_id' => $this->admin->id])
        ->and($byChannel['phone'])->toMatchArray(['requester_kind' => 'other', 'case_id' => null, 'staff_user_id' => null]);
});

it('says why a request cannot be recorded', function () {
    $this->actingAs($this->dpo);
    $record = fn (array $data) => Livewire::test(SubjectRequestsPage::class)->callAction('record', data: [
        'received_at' => sjpAgo(1), 'channel' => 'letter', 'requester_kind' => 'case_filer', 'case_reference' => 'GMS-2026-560001',
        'rights' => ['access'], 'summary' => SJP_SUMMARY, ...$data,
    ]);

    $record(['case_reference' => 'GMS-2026-569999']);
    expect(sjpNotices())->toBe(['Not changed No case has that reference.']);
    $record(['requester_kind' => 'staff_member', 'staff_email' => 'nobody.sjp@gms.invalid']);
    expect(sjpNotices())->toBe(['Not changed No staff account has that email.']);
    $record(['received_at' => sjpAgo(-1)]);
    expect(sjpNotices())->toBe(['Not changed A request cannot be received in the future.']);
    $record(['channel' => 'site'])->assertHasActionErrors(['channel' => 'in']);
    $record(['case_reference' => '', 'summary' => 'short', 'rights' => []])
        ->assertHasActionErrors(['case_reference' => 'required', 'summary' => 'min', 'rights' => 'required']);
    $record(['requester_kind' => 'staff_member', 'staff_email' => ''])->assertHasActionErrors(['staff_email' => 'required']);
    Livewire::test(SubjectRequestsPage::class)->mountAction('record')
        ->fillForm(['requester_kind' => 'staff_member'])->assertFormFieldHidden('case_reference')->assertFormFieldVisible('staff_email')
        ->fillForm(['requester_kind' => 'other'])->assertFormFieldVisible('case_reference')->assertFormFieldHidden('staff_email');

    expect(app(SubjectRequests::class)->list($this->dpo))->toBe([]);
});

it('lets the DPO extend a request once and close it, saying why when they cannot', function () {
    $id = sjpRecord(5, rights: ['erasure']);
    $this->actingAs($this->dpo);
    $dueOn = CarbonImmutable::now(EthiopianCalendar::timezone())->subDays(5)->addDays(30);

    Livewire::test(SubjectRequestsPage::class)
        ->assertActionVisible('record')->assertTableActionVisible('extend', $id)->assertTableActionVisible('close', $id)
        ->callTableAction('extend', $id, ['to' => $dueOn->addDays(31)->toDateString(), 'reason' => 'Synthetic: the paper file is in the archive.']);
    expect(sjpNotices()[0])->toStartWith('Not changed The request is incomplete or inconsistent');

    Livewire::test(SubjectRequestsPage::class)
        ->callTableAction('extend', $id, ['to' => $dueOn->addDays(20)->toDateString(), 'reason' => 'short'])
        ->assertHasTableActionErrors(['reason' => 'min']);
    Livewire::test(SubjectRequestsPage::class)
        ->callTableAction('extend', $id, ['to' => $dueOn->addDays(20)->toDateString(), 'reason' => 'Synthetic: the paper file is in the archive.'])
        ->assertHasNoTableActionErrors()->assertSee('extended from')
        ->assertTableActionHidden('extend', $id);
    expect(sjpNotices())->toBe(['Saved'])
        ->and(sjpEntry($id))->toMatchArray(['extended_to' => $dueOn->addDays(20)->toDateString(), 'extension_reason' => 'Synthetic: the paper file is in the archive.']);

    // A legal hold on the case's office: erasure cannot be fulfilled.
    DB::statement('RESET ROLE');
    DB::insert(
        "INSERT INTO audit.legal_holds (scope_kind, office_id, reason_code, reason, placed_by, place_step_up_grant_id) VALUES ('office', ?, 'litigation', 'Synthetic: kept for a court.', ?, gen_random_uuid())",
        [$this->office, $this->dpo->id],
    );
    DB::statement('SET ROLE gms_staff');
    Livewire::test(SubjectRequestsPage::class)
        ->callTableAction('close', $id, ['outcome' => 'fulfilled', 'note' => SJP_NOTE]);
    expect(sjpNotices())->toBe(['Not changed A legal hold covers the case, so a request to erase it cannot be fulfilled.']);
    Livewire::test(SubjectRequestsPage::class)
        ->callTableAction('close', $id, ['outcome' => 'closed', 'note' => 'short'])
        ->assertHasTableActionErrors(['outcome' => 'in', 'note' => 'min']);

    Livewire::test(SubjectRequestsPage::class)
        ->callTableAction('close', $id, ['outcome' => 'refused', 'note' => SJP_NOTE])
        ->assertHasNoTableActionErrors()->assertSee('Refused')
        ->assertTableActionHidden('close', $id)->assertTableActionHidden('extend', $id);
    expect(sjpNotices())->toBe(['Saved'])
        ->and(sjpEntry($id))->toMatchArray(['outcome' => 'refused', 'outcome_note' => SJP_NOTE]);

    // Closed without an extension: nothing more to do on it.
    $withdrawn = sjpRecord(4);
    app(SubjectRequests::class)->close($this->dpo, $withdrawn, 'withdrawn', SJP_NOTE);
    Livewire::test(SubjectRequestsPage::class)
        ->assertTableActionHidden('extend', $withdrawn)->assertTableActionHidden('close', $withdrawn);
});

it('offers no change once the DPO\'s role has ended, while the page is open', function () {
    $id = sjpRecord(3);
    $this->actingAs($this->dpo);
    $page = Livewire::test(SubjectRequestsPage::class)->assertTableActionVisible('close', $id);

    DB::statement('RESET ROLE');
    DB::update("UPDATE access.role_assignments SET valid_from = now() - interval '2 days', valid_to = now() - interval '1 day' WHERE staff_user_id = ?", [$this->dpo->id]);
    DB::statement('SET ROLE gms_staff');

    $page->assertActionHidden('record')->assertTableActionHidden('extend', $id)->assertTableActionHidden('close', $id);
    expect(sjpEntry($id)['closed_at'])->toBeNull();
});
