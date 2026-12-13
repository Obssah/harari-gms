<?php

use App\Actions\Cases\AddReportedParty;
use App\Domain\Cases\CaseQueue;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Filament\Pages\NotificationsPage;
use App\Filament\Pages\QueuesPage;
use App\Filament\Pages\SearchPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| Leak tests per screen (staff-console-map.md §8 item 4; issue #580;
| domain-model.md §5; Q35, Q81). A case names official X as a reported
| party. X, and X's line manager, then see nothing of it on C02 My work,
| any C03 queue tab, C04 search, C05 (404), or the notification centre,
| and a duplicate hint on another case never names it (the table refuses
| one that would, TM-7.3). A colleague in the same office, who is not
| excluded, sees it on each, so every check could fail. The site runs as
| gms_staff, so RLS and the exclusion set apply.
| Synthetic directory, staff and cases only.
*/

/** A member of staff who can sign in, with $role in $office, or in the region (null). */
function lktStaff(string $email, string $role, ?string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-lkt';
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

/** A post in the office's one unit, under $parent. */
function lktPosition(string $code, int $rank, ?string $parent = null): string
{
    $unit = DB::scalar('SELECT id FROM directory.units WHERE office_id = ?', [test()->office])
        ?? DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-LKT', 'Synthetic unit Lkt') RETURNING id", [test()->office]);

    return (string) DB::scalar(
        "INSERT INTO directory.positions (unit_id, code, title, rank, parent_position_id) VALUES (?, ?, 'Synthetic post', ?, ?) RETURNING id",
        [$unit, $code, $rank, $parent],
    );
}

/** A case of the office in investigation since yesterday, escalated to level 1, accepted by $officer. */
function lktCase(string $reference, StaffUser $officer): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        "INSERT INTO cases.cases (reference, lead_office_id, created_at, state_changed_at) VALUES (?, ?, now() - interval '3 days', now() - interval '2 days') RETURNING id",
        [$reference, test()->office],
    );
    DB::update("UPDATE cases.cases SET state = 'investigation', state_changed_at = now() - interval '1 day' WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::statement('SET session_replication_role = replica');
    DB::update('UPDATE cases.cases SET escalation_level = 1 WHERE id = ?', [$id]);
    DB::statement('SET session_replication_role = origin');
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$id, test()->office, $officer->id]);

    return $id;
}

/** An escalation step an hour ago that alerted $to at level 1. */
function lktAlert(string $case, StaffUser $to): void
{
    $event = (string) DB::scalar(
        "INSERT INTO sla.escalation_events (case_id, from_level, level, trigger, reason, occurred_at)
         VALUES (?, 0, 1, 'threshold', 'at_risk', now() - interval '1 hour') RETURNING id",
        [$case],
    );
    DB::insert('INSERT INTO sla.escalation_alerts (event_id, staff_id, at_level) VALUES (?, ?, 1)', [$event, $to->id]);
}

/** Every C03 tab, by its key. @return list<string> */
function lktQueues(): array
{
    return array_map(fn (CaseQueue $queue): string => $queue->value, CaseQueue::cases());
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Lkt');
    $this->approver = $this->staff('Approver Lkt');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-LKT-A', 'Synthetic Office Lkt') RETURNING id");

    $this->official = lktStaff('official.lkt@gms.invalid', 'case_officer', $this->office);
    $this->manager = lktStaff('manager.lkt@gms.invalid', 'supervisor', $this->office);
    $this->colleague = lktStaff('colleague.lkt@gms.invalid', 'supervisor', $this->office);
    $this->adder = lktStaff('adder.lkt@gms.invalid', 'supervisor', null);

    $managerPost = lktPosition('P-MGR-LKT', 7);
    $officialPost = lktPosition('P-OFF-LKT', 3, $managerPost);
    DB::insert("INSERT INTO directory.officials (position_id, display_name, staff_user_id) VALUES (?, 'Synthetic Manager Lkt', ?)", [$managerPost, $this->manager->id]);
    $namedOfficial = (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name, staff_user_id) VALUES (?, 'Synthetic Official Lkt', ?) RETURNING id", [$officialPost, $this->official->id]);

    // The official holds the case, and the ladder alerted all three, before anyone named the official.
    $this->case = lktCase('HR-2026-LKT01', $this->official);
    foreach ([$this->official, $this->manager, $this->colleague] as $person) {
        lktAlert($this->case, $person);
    }
    $this->other = lktCase('HR-2026-LKT02', $this->colleague);
    DB::insert(
        "INSERT INTO ai.suggestions (case_id, capability, locale, model, model_version, input_hash, output)
         VALUES (?, 'duplicate', 'am', 'synthetic-e5', '2026.1', ?, ?::jsonb)",
        [$this->other, str_repeat('a1', 32), json_encode(['score' => 0.93], JSON_THROW_ON_ERROR)],
    );

    app(AddReportedParty::class)->handle($this->adder, $this->case, $this->office, $namedOfficial, '192.0.2.80');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('excludes the named official and their line manager, and nobody else in the office', function () {
    expect(DB::select('SELECT staff_id::text AS staff_id, source FROM cases.case_exclusions WHERE case_id = ? ORDER BY source', [$this->case]))
        ->toEqual([
            (object) ['staff_id' => $this->manager->id, 'source' => 'line_manager'],
            (object) ['staff_id' => $this->official->id, 'source' => 'reported_official'],
        ]);
});

it('shows the case to a colleague who is not excluded, on every screen', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->colleague);

    Livewire::test(MyWorkPage::class)->assertSee('HR-2026-LKT01');
    Livewire::test(QueuesPage::class)->filterTable('queue', 'escalated_to_me')->assertSee('HR-2026-LKT01');
    expect(Livewire::test(SearchPage::class)->searchTable('HR-2026-LKT01')->instance()->getTableRecords())->toHaveCount(1);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertSee('HR-2026-LKT01');
    Livewire::test(NotificationsPage::class)->assertSee('HR-2026-LKT01');
});

it('shows the excluded person nothing of the case on My work, the queues, search or notifications', function (string $who) {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->{$who});

    Livewire::test(MyWorkPage::class)->assertOk()->assertDontSee('HR-2026-LKT01');
    foreach (lktQueues() as $queue) {
        Livewire::test(QueuesPage::class)->filterTable('queue', $queue)->assertDontSee('HR-2026-LKT01');
    }
    // The search box keeps what was typed, so count the rows rather than look for the text.
    expect(Livewire::test(SearchPage::class)->searchTable('HR-2026-LKT01')->instance()->getTableRecords())->toHaveCount(0);
    Livewire::test(SearchPage::class)->searchTable('LKT')->assertDontSee('HR-2026-LKT01');

    $centre = Livewire::test(NotificationsPage::class)
        ->assertDontSee('HR-2026-LKT01')
        ->assertSee('Nothing for you now.')
        ->instance()->centre();
    expect($centre['unread'])->toBe(0);
})->with(['official', 'manager']);

it('keeps the case out of each page\'s Livewire state too, not only its text (threat model §6.3)', function (string $who) {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->{$who});

    // What the browser gets: the HTML and the snapshot, the component's state.
    $sent = fn (Testable $page): string => $page->html().json_encode($page->snapshot, JSON_THROW_ON_ERROR);
    $pages = [Livewire::test(MyWorkPage::class), Livewire::test(NotificationsPage::class)];
    foreach (lktQueues() as $queue) {
        $pages[] = Livewire::test(QueuesPage::class)->filterTable('queue', $queue);
    }
    $search = Livewire::test(SearchPage::class)->searchTable('LKT');
    // The search term is in the state, so the snapshot read is the real one.
    expect($sent($search))->toContain('"LKT"');
    foreach ([...$pages, $search] as $page) {
        expect($sent($page))->not->toContain('HR-2026-LKT01')->not->toContain($this->case);
    }

    // The colleague's My work holds the case, so the check above could fail.
    $this->actingAs($this->colleague);
    expect($sent(Livewire::test(MyWorkPage::class)))->toContain('HR-2026-LKT01')->toContain($this->case);
})->with(['official', 'manager']);

it('never names the case in a duplicate hint on another case', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->manager);

    Livewire::test(CasePage::class, ['case' => $this->other])
        ->assertSee('HR-2026-LKT02')
        ->assertSee('Possible duplicate')
        ->assertDontSee('HR-2026-LKT01')
        ->assertDontSee($this->case);
});

it('refuses a duplicate hint that would name the case, even from the table owner (TM-7.3)', function (array $output) {
    $state = null;
    DB::beginTransaction();
    try {
        DB::insert(
            "INSERT INTO ai.suggestions (case_id, capability, locale, model, model_version, input_hash, output)
             VALUES (?, 'duplicate', 'am', 'synthetic-e5', '2026.1', ?, ?::jsonb)",
            [$this->other, str_repeat('b2', 32), json_encode($output, JSON_THROW_ON_ERROR)],
        );
    } catch (QueryException $e) {
        $state = $e->getCode();
    } finally {
        DB::rollBack();
    }

    expect($state)->toBe('23514')
        ->and(DB::scalar("SELECT count(*) FROM ai.suggestions WHERE case_id = ? AND output::text LIKE '%LKT01%'", [$this->other]))->toBe(0);
})->with([
    'its reference' => [['of' => 'HR-2026-LKT01']],
    'its id beside a score' => [fn () => ['score' => 0.93, 'case_id' => $this->case]],
    'its reference as the score' => [['score' => 'HR-2026-LKT01']],
]);

it('answers 404 to the excluded person for the case page, saying nothing about it', function (string $who) {
    StaffSession::start(session()->driver());

    $this->actingAs($this->{$who})->get(CasePage::urlFor($this->case))
        ->assertNotFound()
        ->assertDontSee('HR-2026-LKT01');
})->with(['official', 'manager']);
