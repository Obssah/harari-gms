<?php

use App\Filament\Admin\Pages\AuditLogPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C20 audit log page (issue #548; issue #240; Q88), for an auditor or
| the DPO: find events by who acted, the case, the action and the days,
| 50 at a time, and export them with a step-up. Fixtures by the test
| superuser; the site itself as gms_staff, so the audit table's policy
| applies. Synthetic staff, cases and events only.
*/

/** A staff member who can sign in, with $role across the region, or in $office. */
function alpStaff(string $email, string $role, ?string $office = null): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-alp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$user->id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** $who's current authenticator code. */
function alpCode(StaffUser $who): string
{
    // Each step-up in a test stands for a fresh code, so forget the last one taken.
    Cache::flush();

    return (new Google2FA)->getCurrentOtp((string) $who->getAppAuthenticationSecret());
}

/** Runs $call as the test superuser, then goes back to gms_staff. */
function alpAsOwner(Closure $call): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $call();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** Writes one event on the chain, as the owner; returns its id. */
function alpEvent(string $kind, ?string $actor, ?string $role, string $action, ?string $case = null, ?string $subject = null, string $data = '{}'): int
{
    return (int) alpAsOwner(function () use ($kind, $actor, $role, $action, $case, $subject, $data) {
        DB::select('SELECT audit.append(?, ?::uuid, ?, ?, ?::uuid, ?, ?::jsonb, NULL)', [$kind, $actor, $role, $action, $case, $subject, $data]);

        return DB::scalar('SELECT max(id) FROM audit.events');
    });
}

/** The filters, as the table takes them. */
function alpFind(array $find): array
{
    return ['find' => [...['actor' => null, 'reference' => null, 'action' => null, 'from' => null, 'to' => null], ...$find]];
}

/** Today in Addis Ababa, as the date fields take it. */
function alpToday(): string
{
    return CarbonImmutable::now(EthiopianCalendar::timezone())->format('Y-m-d');
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Alp');
    $this->approver = $this->staff('Approver Alp');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-ALP-A', 'Synthetic Office Alp') RETURNING id");
    $this->auditor = alpStaff('auditor.alp@gms.invalid', 'auditor');
    $this->dpo = alpStaff('dpo.alp@gms.invalid', 'dpo');
    $this->officer = alpStaff('officer.alp@gms.invalid', 'case_officer', $this->office);
    $this->admin = alpStaff('admin.alp@gms.invalid', 'administrator');
    $this->case = $this->case('GMS-2019-548001', $this->office);
    $this->hidden = $this->case('GMS-2019-548002', $this->office);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->hidden, $this->auditor->id]);
    DB::statement('SET ROLE gms_staff');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for an auditor or the DPO only', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return AuditLogPage::canAccess();
    })->call($this);

    expect(AuditLogPage::canAccess())->toBeFalse()
        ->and([$who($this->auditor), $who($this->dpo), $who($this->officer), $who($this->admin)])->toBe([true, true, false, false]);

    StaffSession::start(session()->driver());
    $this->actingAs($this->auditor)->get('/admin/audit-log')->assertOk()->assertSee('Audit log')->assertSee('Every event on the audit log that you may read');
});

it('refuses the page over HTTP to an administrator', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->admin)->get('/admin/audit-log')->assertForbidden();
});

it('finds events by who acted, the case, the action and the days, newest first', function () {
    $first = alpEvent('staff', $this->officer->id, 'case_officer', 'synthetic.alp.viewed', $this->case, 'cases.cases:'.$this->case, '{"tab": "overview"}');
    $second = alpEvent('citizen', null, null, 'synthetic.alp.filed', $this->case);
    $third = alpEvent('system', null, null, 'synthetic.alpine');
    $out = alpEvent('staff', $this->officer->id, 'case_officer', 'synthetic.alp.viewed', $this->hidden);

    $this->actingAs($this->auditor);
    $page = Livewire::test(AuditLogPage::class)
        ->filterTable('find', alpFind(['action' => 'synthetic.alp'])['find'])
        ->assertCanSeeTableRecords([(string) $second, (string) $first], inOrder: true)
        ->assertCanNotSeeTableRecords([(string) $third, (string) $out])
        ->assertSeeInOrder([
            'A citizen', 'synthetic.alp.filed', 'GMS-2019-548001',
            'Staff officer.alp@gms.invalid', 'case_officer', 'synthetic.alp.viewed', 'GMS-2019-548001', 'cases.cases:'.$this->case, '{"tab":"overview"}',
        ]);

    $records = fn (array $find): array => array_map(strval(...), array_keys($page->instance()->events(alpFind($find))));
    expect($records(['action' => 'synthetic']))->toBe([(string) $third, (string) $second, (string) $first])
        ->and($records(['action' => 'synthetic.alp.viewed', 'actor' => 'OFFICER.alp@gms.invalid']))->toBe([(string) $first])
        ->and($records(['action' => 'synthetic', 'reference' => 'gms-2019-548001']))->toBe([(string) $second, (string) $first])
        ->and($records(['action' => 'synthetic', 'from' => alpToday(), 'to' => alpToday()]))->toBe([(string) $third, (string) $second, (string) $first])
        ->and($records(['action' => 'synthetic', 'from' => CarbonImmutable::parse(alpToday())->addDay()->format('Y-m-d')]))->toBe([])
        ->and($records(['action' => 'synthetic', 'to' => CarbonImmutable::parse(alpToday())->subDay()->format('Y-m-d')]))->toBe([])
        ->and($records(['action' => 'synthetic', 'actor' => '   ', 'reference' => ' ', 'from' => 'soon', 'to' => 'later']))->toBe([(string) $third, (string) $second, (string) $first])
        ->and($page->instance()->problem)->toBeNull();

    $shown = $page->instance()->events(alpFind(['action' => 'synthetic']));
    expect($shown[$first]['when'])->toBe(alpAsOwner(fn () => DB::scalar("SELECT to_char(occurred_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI:SS') FROM audit.events WHERE id = ?", [$first])))
        ->and($shown[$first]['details'])->toBe('{"tab":"overview"}')
        ->and($shown[$second]['details'])->toBeNull();

    expect($records(['actor' => 'nobody.alp@gms.invalid']))->toBe([])
        ->and($page->instance()->problem)->toBe('No staff account has the email nobody.alp@gms.invalid.')
        ->and($records(['reference' => 'GMS-2019-548002']))->toBe([])
        ->and($page->instance()->problem)->toBe('No case you may see has the reference GMS-2019-548002.')
        ->and($records(['from' => alpToday(), 'to' => CarbonImmutable::parse(alpToday())->subDays(2)->format('Y-m-d')]))->toBe([])
        ->and($page->instance()->problem)->toBe('The range ends before it starts.');

    $page->filterTable('find', alpFind(['actor' => 'nobody.alp@gms.invalid'])['find'])
        ->assertSee('No staff account has the email nobody.alp@gms.invalid.');
    Livewire::test(AuditLogPage::class)->filterTable('find', alpFind(['action' => 'synthetic.nothing'])['find'])->assertSee('No event matches.');
});

it('shows 50 events at a time, and goes on to older ones', function () {
    $ids = [];
    for ($i = 0; $i < 51; $i++) {
        $ids[] = (string) alpEvent('system', null, null, 'synthetic.alp.page');
    }
    $newest = array_reverse($ids);

    $this->actingAs($this->dpo);
    $page = Livewire::test(AuditLogPage::class)
        ->filterTable('find', alpFind(['action' => 'synthetic.alp.page'])['find'])
        ->assertCanSeeTableRecords(array_slice($newest, 0, 50))
        ->assertCanNotSeeTableRecords([$ids[0]])
        ->assertActionVisible('older')
        ->assertActionHidden('newest')
        ->callAction('older')
        ->assertCanSeeTableRecords([$ids[0]])
        ->assertCanNotSeeTableRecords([$newest[0]])
        ->assertActionHidden('older')
        ->assertActionVisible('newest');
    expect($page->get('before'))->toBe((int) $ids[1]);

    $page->callAction('newest')->assertCanSeeTableRecords([$newest[0]])->assertActionHidden('newest');
    expect($page->get('before'))->toBeNull();

    $page->callAction('older')->assertCanSeeTableRecords([$ids[0]])
        ->filterTable('find', alpFind(['action' => 'synthetic.alp'])['find'])
        ->assertCanSeeTableRecords([$newest[0]])
        ->assertCanNotSeeTableRecords([$ids[0]]);
    expect($page->get('before'))->toBeNull();
});

it('exports the events of the days chosen with the filters set, after a step-up', function () {
    alpEvent('staff', $this->officer->id, 'case_officer', 'synthetic.alp.viewed', $this->case);
    alpEvent('system', null, null, 'synthetic.other');

    $this->actingAs($this->auditor);
    Livewire::test(AuditLogPage::class)
        ->assertActionExists('export', fn (Action $a): bool => $a->getModalDescription() === 'A CSV of the events from the first day to the last, at most 31 days and 10 000 events, with the filters now set. The export is itself recorded in the audit log.')
        ->callAction('export', data: ['from' => '', 'to' => '', 'step_up_code' => ''])
        ->assertHasActionErrors(['from' => 'required', 'to' => 'required', 'step_up_code' => 'required']);
    Livewire::test(AuditLogPage::class)
        ->callAction('export', data: ['from' => alpToday(), 'to' => CarbonImmutable::parse(alpToday())->subDay()->format('Y-m-d'), 'step_up_code' => '123456'])
        ->assertHasActionErrors(['to' => 'after_or_equal']);

    $code = alpCode($this->auditor);
    Livewire::test(AuditLogPage::class)
        ->callAction('export', data: ['from' => alpToday(), 'to' => alpToday(), 'step_up_code' => $code === '000000' ? '111111' : '000000'])
        ->assertNotified('That code is not right. Try the newest code.');
    Livewire::test(AuditLogPage::class)
        ->callAction('export', data: ['from' => CarbonImmutable::parse(alpToday())->subDays(40)->format('Y-m-d'), 'to' => alpToday(), 'step_up_code' => alpCode($this->auditor)])
        ->assertNotified(Notification::make()->danger()->title('Not exported')->body('An export covers at most 31 days.'));
    Livewire::test(AuditLogPage::class)
        ->filterTable('find', alpFind(['reference' => 'GMS-2019-548002'])['find'])
        ->callAction('export', data: ['from' => alpToday(), 'to' => alpToday(), 'step_up_code' => alpCode($this->auditor)])
        ->assertNotified(Notification::make()->danger()->title('Not exported')->body('No case you may see has the reference GMS-2019-548002.'));
    expect(alpAsOwner(fn () => DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'audit.exported'")))->toBe(0);

    $day = CarbonImmutable::parse(alpToday())->format('Ymd');
    $download = Livewire::test(AuditLogPage::class)
        ->filterTable('find', alpFind(['action' => 'synthetic.alp'])['find'])
        ->callAction('export', data: ['from' => alpToday(), 'to' => alpToday(), 'step_up_code' => alpCode($this->auditor)])
        ->assertHasNoActionErrors()
        ->assertFileDownloaded("audit-{$day}-{$day}.csv");
    $csv = base64_decode((string) data_get($download->effects, 'download.content'), true);
    expect($csv)->toContain('synthetic.alp.viewed')
        ->and($csv)->not->toContain('synthetic.other');

    $exported = alpAsOwner(fn () => DB::selectOne("SELECT actor_ref::text AS actor, data FROM audit.events WHERE action = 'audit.exported'"));
    expect($exported->actor)->toBe($this->auditor->id)
        ->and(json_decode($exported->data, true, 512, JSON_THROW_ON_ERROR))->toMatchArray(['action' => 'synthetic.alp', 'rows' => 1]);
});

it('shows the last check of the chain as a badge above the table (screen C20, issue #1220)', function () {
    alpEvent('system', null, null, 'synthetic.alp.chain');
    alpEvent('system', null, null, 'synthetic.alp.chain');
    $head = (int) alpAsOwner(fn () => DB::scalar('SELECT max(id) FROM audit.events'));
    $this->actingAs($this->auditor);

    expect(Livewire::test(AuditLogPage::class)->instance()->chain())
        ->toBe(['state' => 'unchecked', 'entries' => $head, 'checked_at' => null, 'newer' => $head]);
    Livewire::test(AuditLogPage::class)
        ->assertSee('Chain not checked yet · '.number_format($head).' entries')
        ->assertSee(number_format($head).' newer events are not checked yet.')
        ->assertSee('Audit integrity');

    $at = alpAsOwner(fn () => DB::scalar(
        "INSERT INTO audit.chain_checks (checked_by, up_to_event_id, events_checked, anchors) VALUES (NULL, ?, ?, 0)
         RETURNING to_char(checked_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI')",
        [$head - 1, $head - 1],
    ));
    $this->actingAs($this->dpo);
    expect(Livewire::test(AuditLogPage::class)->instance()->chain())
        ->toBe(['state' => 'sound', 'entries' => $head - 1, 'checked_at' => $at, 'newer' => 1]);
    Livewire::test(AuditLogPage::class)
        ->assertSee('Chain verified · '.number_format($head - 1).' entries')
        ->assertSee('Checked '.$at.'.')
        ->assertSee('1 newer event is not checked yet.')
        ->assertDontSee('Chain problem found');

    alpAsOwner(fn () => DB::insert(
        "INSERT INTO audit.chain_checks (checked_by, up_to_event_id, events_checked, first_bad_id, problem, anchors) VALUES (NULL, ?, ?, 1, 'altered', 0)",
        [$head, $head],
    ));
    expect(Livewire::test(AuditLogPage::class)->instance()->chain())->toMatchArray(['state' => 'problem', 'entries' => $head, 'newer' => 0]);
    Livewire::test(AuditLogPage::class)
        ->assertSee('Chain problem found')
        ->assertDontSee('Chain verified')
        ->assertDontSee('not checked yet');
});

it('shows each event\'s chain hash, short, with the whole hash on hover (screen C20, issue #1220)', function () {
    $event = alpEvent('staff', $this->officer->id, 'case_officer', 'synthetic.alp.hash', $this->case);
    $hash = (string) alpAsOwner(fn () => DB::scalar("SELECT encode(hash, 'hex') FROM audit.events WHERE id = ?", [$event]));
    $short = substr($hash, 0, 4).'…'.substr($hash, -4);

    $this->actingAs($this->auditor);
    $page = Livewire::test(AuditLogPage::class);
    $shown = $page->instance()->events(alpFind(['action' => 'synthetic.alp.hash']));
    expect($shown[$event]['hash'])->toBe($hash)
        ->and($shown[$event]['short_hash'])->toBe($short)
        ->and(strlen($hash))->toBe(64)
        ->and(AuditLogPage::shortHash(null))->toBeNull();

    Livewire::test(AuditLogPage::class)
        ->assertSeeInOrder(['Address', 'Hash'])
        ->assertSee($short)
        ->assertSee($hash);
});
