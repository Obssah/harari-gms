<?php

use App\Actions\Cases\ShowCasePlace;
use App\Actions\Evidence\ListEvidenceCustody;
use App\Actions\Sla\WorkingDaysLeft;
use App\Domain\Cases\CaseNotFound;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Calendar\EthiopianCalendar;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The case page laid out as the Gate D prototype's workspace (screen C05;
| issue #1179): the header band with its chips, the three deadline tiles,
| the named-official chip, the state strip, the seven tabs and the AI side
| panel. A tab only shows or hides sections: every section stays on the
| page, in its order. Fixtures by the test superuser; the site as
| gms_staff. Synthetic staff, offices and cases only.
*/

const CWL_TABS = ['overview', 'messages', 'notes', 'evidence', 'tasks', 'related', 'audit'];

/** A staff member who can sign in, with one role in force in $office. */
function cwlStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cwl';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** A case of $office in $state, filed on the web in Amharic by an anonymous filer, accepted by $officer. */
function cwlCase(string $reference, string $state, string $office, StaffUser $officer): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        "INSERT INTO cases.cases (reference, lead_office_id, channel, identity_mode, locale, created_at, state_changed_at)
         VALUES (?, ?, 'web', 'anonymous', 'am', now() - interval '6 days', now() - interval '6 days') RETURNING id",
        [$reference, $office],
    );
    DB::update("UPDATE cases.cases SET state = ?, state_changed_at = now() - interval '5 days' WHERE id = ?", [$state, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$id, $office, $officer->id]);

    return $id;
}

/** A moment in both calendars with its time, as the header shows it. */
function cwlBoth(string $value): string
{
    return app(EthiopianCalendar::class)->format(CarbonImmutable::parse($value), withTime: true);
}

/** The page's HTML for $case, as $user opens it, without Livewire's morph markers around @if blocks. */
function cwlHtml(StaffUser $user, string $case): string
{
    StaffSession::start(session()->driver());
    $html = (string) test()->actingAs($user)->get(CasePage::urlFor($case))->assertOk()->getContent();

    return str_replace(['<!--[if BLOCK]><![endif]-->', '<!--[if ENDBLOCK]><![endif]-->'], '', $html);
}

/**
 * Runs $work as the test superuser, then goes back to gms_staff.
 *
 * @template T
 *
 * @param  Closure(): T  $work
 * @return T
 */
function cwlAsOwner(Closure $work): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $work();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cwl');
    $this->approver = $this->staff('Approver Cwl');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CWL-A', 'Synthetic Office Cwl') RETURNING id");
    $this->officer = cwlStaff('officer.cwl@gms.invalid', 'case_officer', $this->office);
    $this->case = cwlCase('GMS-2019-117901', 'investigation', $this->office, $this->officer);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('heads the page with the case number, its chips, the category as the title line and the lead office', function () {
    DB::statement('RESET ROLE');
    DB::update('UPDATE cases.cases SET is_urgent = true, escalation_level = 2 WHERE id = ?', [$this->case]);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    $page = Livewire::test(CasePage::class, ['case' => $this->case])->instance();
    $head = $page->head();

    expect($head['reference'])->toBe('GMS-2019-117901')
        ->and(array_column($head['chips'], 'label'))->toBe([
            'Investigation',
            'Citizen sees: '.$page->overview()['public_stage'],
            MyWorkPage::state('anonymous'),
            MyWorkPage::state('web').' · Amharic',
            'Urgent',
            'Escalation level L2',
        ])
        ->and($head['chips'][2]['icon'])->toBe('heroicon-m-eye-slash')
        ->and($head['title'])->toBe('Category not chosen yet')
        ->and($head['office'])->toBe('Synthetic Office Cwl')
        ->and($head['excluded'])->toBeNull();

    $html = cwlHtml($this->officer, $this->case);
    expect($html)->toContain('<span class="console-case-ref">GMS-2019-117901</span>')
        ->toContain('<p class="console-case-title">Category not chosen yet</p>')
        ->toContain('<p class="console-case-office">Synthetic Office Cwl</p>')
        // The band comes first, and the sections it sums up all stay below it.
        ->and(strpos($html, 'console-case-head'))->toBeLessThan(strpos($html, 'Where the case is'));
});

it('counts the named officials the case is kept from, and leaves an unknown official out', function () {
    DB::statement('RESET ROLE');
    $other = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CWL-B', 'Synthetic Office Cwl B') RETURNING id");
    $unit = DB::scalar("INSERT INTO directory.units (office_id, code, name) VALUES (?, 'U-1', 'Synthetic unit Cwl') RETURNING id", [$other]);
    $position = DB::scalar("INSERT INTO directory.positions (unit_id, code, title, rank) VALUES (?, 'P-CWL', 'Synthetic clerk Cwl', 2) RETURNING id", [$unit]);
    $official = (string) DB::scalar("INSERT INTO directory.officials (position_id, display_name, active) VALUES (?, 'Synthetic Clerk Cwl', true) RETURNING id", [$position]);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('add_party', data: ['office' => $other, 'official' => $official])
        ->assertHasNoActionErrors();

    expect(Livewire::test(CasePage::class, ['case' => $this->case])->instance()->head()['excluded'])->toBe('Named official excluded: 1')
        ->and(cwlHtml($this->officer, $this->case))->toContain('Named official excluded: 1');
});

it('shows three deadline tiles: the receipt at filing, then the first response and the resolution clocks', function () {
    DB::statement('RESET ROLE');
    DB::insert(
        "INSERT INTO sla.case_clocks (case_id, kind, generation, policy_version_id, started_at, original_due_at, due_at, stopped_at, met_original)
         SELECT case_id, 'first_response', 1, policy_version_id, started_at, started_at + interval '3 days', started_at + interval '3 days', started_at + interval '1 day', true
         FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'",
        [$this->case],
    );
    $due = (string) DB::scalar("SELECT sla.clock_due_at(k, now()) FROM sla.case_clocks k WHERE case_id = ? AND kind = 'resolution' AND stopped_at IS NULL", [$this->case]);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    $page = Livewire::test(CasePage::class, ['case' => $this->case])->instance();
    $tiles = $page->deadlines();
    $left = app(WorkingDaysLeft::class)->handle($this->officer, $due);

    expect(array_column($tiles, 'label'))->toBe(['Receipt', 'First response', 'Resolution'])
        ->and($tiles[0])->toBe(['label' => 'Receipt', 'value' => 'Given at filing', 'note' => cwlBoth((string) $page->overview()['filed_at_raw']), 'tone' => 'ok'])
        ->and($tiles[1]['value'])->toBe('Stopped, on time')
        ->and($tiles[1]['tone'])->toBe('ok')
        ->and($left)->toBeGreaterThan(0)
        ->and($tiles[2]['value'])->toBe(trans_choice(':count working day left|:count working days left', $left))
        ->and($tiles[2]['note'])->toBe('Due '.cwlBoth($due))
        ->and($tiles[2]['note'])->toContain(' EC (')
        ->and($tiles[2]['tone'])->toBe($left <= 2 ? 'soon' : 'ok');
});

it('marks a clock past its due day late, by the working days since', function () {
    // A running clock only moves later (sla.guard_clock), so the fixture turns the guard off for one change.
    DB::statement('RESET ROLE');
    DB::statement('ALTER TABLE sla.case_clocks DISABLE TRIGGER guard_clock');
    DB::update("UPDATE sla.case_clocks SET started_at = now() - interval '200 days', original_due_at = now() - interval '170 days', due_at = now() - interval '170 days' WHERE case_id = ? AND kind = 'resolution' AND stopped_at IS NULL", [$this->case]);
    DB::statement('ALTER TABLE sla.case_clocks ENABLE TRIGGER guard_clock');
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    $tile = Livewire::test(CasePage::class, ['case' => $this->case])->instance()->deadlines()[2];

    expect($tile['value'])->toMatch('/^\d+ working days late$/')
        ->and($tile['tone'])->toBe('late');
});

it('says a clock that has not started has not', function () {
    $this->actingAs($this->officer);

    // The fixture's case went straight to investigation: no first-response clock ran.
    $tile = Livewire::test(CasePage::class, ['case' => $this->case])->instance()->deadlines()[1];

    expect($tile)->toBe(['label' => 'First response', 'value' => 'Not started yet', 'note' => null, 'tone' => 'idle']);
});

it('draws the states in order and marks the case\'s own, with the waiting states only when the case is in one', function () {
    $this->actingAs($this->officer);
    $label = fn (string $state): string => MyWorkPage::state($state);

    $steps = Livewire::test(CasePage::class, ['case' => $this->case])->instance()->steps();
    expect($steps)->toBe([
        ['label' => $label('registered'), 'at' => 'before'],
        ['label' => $label('triage'), 'at' => 'before'],
        ['label' => $label('assigned'), 'at' => 'before'],
        ['label' => $label('investigation'), 'at' => 'now'],
        ['label' => $label('pending_approval'), 'at' => 'after'],
        ['label' => $label('resolved'), 'at' => 'after'],
        ['label' => $label('closed'), 'at' => 'after'],
    ]);

    DB::statement('RESET ROLE');
    $held = cwlCase('GMS-2019-117902', 'on_hold', $this->office, $this->officer);
    DB::statement('SET ROLE gms_staff');
    $page = Livewire::test(CasePage::class, ['case' => $held])->instance();
    $steps = $page->steps();
    expect([$page->deadlines()[2]['value'], $page->deadlines()[2]['tone']])->toBe(['Paused', 'wait'])
        ->and(array_column($steps, 'label'))->toBe(array_map($label, ['registered', 'triage', 'assigned', 'investigation', 'on_hold', 'pending_approval', 'resolved', 'closed']))
        ->and(array_column($steps, 'at'))->toBe(['before', 'before', 'before', 'before', 'now', 'after', 'after', 'after']);

    $html = cwlHtml($this->officer, $held);
    expect(substr_count($html, 'aria-current="step"'))->toBe(1)
        ->and(preg_match('/<li class="console-case-step console-case-step-now"\s+aria-current="step"\s*><span class="console-case-step-name">'.preg_quote($label('on_hold'), '/').'<\/span><\/li>/', $html))->toBe(1)
        ->and($html)->not->toContain('Current');
});

it('shows the seven tabs, and gives every section of the page a tab, or the side panel to the AI suggestions', function () {
    $html = cwlHtml($this->officer, $this->case);

    expect(CasePage::tabs())->toBe([
        'overview' => 'Overview', 'messages' => 'Public messages', 'notes' => 'Internal notes', 'evidence' => 'Evidence',
        'tasks' => 'Tasks & hearings', 'related' => 'Related', 'audit' => 'Audit trail',
    ]);
    preg_match_all('/<button type="button" class="console-case-tab"[^>]*>([^<]*)<\/button>/', $html, $buttons);
    expect(array_map(fn (string $b): string => html_entity_decode($b), $buttons[1]))->toBe(array_values(CasePage::tabs()))
        ->and(substr_count($html, 'aria-pressed="true"'))->toBe(1);

    // Every section of the view, in its order, is in one tab or is the side panel.
    $view = (string) file_get_contents(resource_path('views/filament/pages/case.blade.php'));
    preg_match_all('/<x-filament::section\b([^>]*)>/', $view, $sections);
    expect($sections[1])->toHaveCount(33);
    $ai = 0;
    foreach ($sections[1] as $attributes) {
        if (str_contains($attributes, 'class="console-case-ai"')) {
            $ai++;
            expect($attributes)->not->toContain('console-case-hidden');

            continue;
        }
        expect(preg_match("/class=\"console-case-part(?: [a-z-]+)?\" x-bind:class=\"\\{ 'console-case-hidden': tab !== '([a-z]+)' \\}\"( x-cloak)?/", $attributes, $m))->toBe(1, $attributes)
            ->and(CWL_TABS)->toContain($m[1])
            // Only the first tab shows before Alpine starts.
            ->and(($m[2] ?? '') === ' x-cloak')->toBe($m[1] !== 'overview');
    }
    expect($ai)->toBe(1);

    // The page still holds every section, whatever the tab.
    expect($html)->toContain('console-case-ai')
        ->and(substr_count(html_entity_decode($html, ENT_QUOTES), "'console-case-hidden': tab !== 'audit'"))->toBeGreaterThanOrEqual(4)
        ->and($html)->toContain('Public messages', 'Internal notes', 'Evidence', 'Tasks, hearings and field visits', 'Related cases', 'Audit trail', 'AI suggestions');
});

it('prints every section on paper, whatever the tab, and puts the AI panel at the side only on wide screens', function () {
    $css = (string) file_get_contents(public_path('css/console.css'));

    // A tab hides sections by a class that only applies on screen, so paper gets them all.
    expect($css)->toContain("@media screen {\n  .console-case-body > .console-case-part.console-case-hidden { display: none; }\n}")
        ->toContain("@media print {\n  .console-case-tabs { display: none; }\n  .console-case-body { display: block; }\n  .console-case-body > .console-case-ai { position: static; }\n}")
        ->not->toContain('!important')
        ->toContain('@media (min-width: 80rem) {'."\n".'  .console-case-body { display: grid; grid-template-columns: minmax(0, 1fr) 20.625rem;');
});

it('counts working days as the SLA calendar does: Monday to Friday, without the holidays', function () {
    $day = fn (string $date): CarbonImmutable => CarbonImmutable::parse($date, WorkingDaysLeft::ZONE);

    // Friday 1 January 2027 to Friday 8 January: Monday to Friday is five days, one of them a holiday.
    expect(WorkingDaysLeft::count($day('2027-01-01'), $day('2027-01-08'), []))->toBe(5)
        ->and(WorkingDaysLeft::count($day('2027-01-01'), $day('2027-01-08'), ['2027-01-07']))->toBe(4)
        // A weekend alone has none; the same day has none.
        ->and(WorkingDaysLeft::count($day('2027-01-08'), $day('2027-01-10'), []))->toBe(0)
        ->and(WorkingDaysLeft::count($day('2027-01-08'), $day('2027-01-08'), []))->toBe(0);

    $this->actingAs($this->officer);
    $left = app(WorkingDaysLeft::class);
    expect($left->handle($this->officer, CarbonImmutable::now(WorkingDaysLeft::ZONE)->setTime(23, 59)->toIso8601String()))->toBe(0)
        ->and($left->handle($this->officer, CarbonImmutable::now()->subDays(20)->toIso8601String()))->toBeLessThan(0)
        ->and($left->handle($this->officer, CarbonImmutable::now()->addDays(20)->toIso8601String()))->toBeGreaterThan(0);
});

it('puts the case\'s state changes and the prototype\'s main buttons first, and every other action under More actions, none twice', function () {
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])->instance();
    $header = (fn (): array => $this->getHeaderActions())->call($page);

    $more = array_pop($header);
    expect($more)->toBeInstanceOf(ActionGroup::class)
        ->and($more->getLabel())->toBe('More actions')
        // It opens over the page, wide enough for the longest labels (issue #1183).
        ->and($more->getDropdownPlacement())->toBe('bottom-start')
        ->and($more->getDropdownWidth())->toBe(Width::Small)
        ->and(array_map(fn (Action $action): ?string => $action->getName(), $header))->toBe([
            ...array_keys(CasePage::simpleTransitions()),
            'propose_resolution', 'transfer_case', 'escalate', 'merge_case', 'link_case', 'request_information', 'declare_conflict',
        ])
        // The prototype's one solid main button; the other main buttons stay outlined.
        ->and($header[4]->isOutlined())->toBeFalse()
        ->and($header[8]->isOutlined())->toBeTrue();

    $parts = $more->getActions();
    $grouped = [];
    foreach ($parts as $part) {
        expect($part)->toBeInstanceOf(ActionGroup::class);
        foreach ($part->getActions() as $action) {
            $grouped[] = $action->getName();
        }
    }
    $all = [...array_map(fn (Action $action): ?string => $action->getName(), $header), ...$grouped];

    // Seven parts by kind, and no part for actions named in none.
    expect($parts)->toHaveCount(7)
        ->and(count($all))->toBe(count(array_unique($all)))
        ->and(count($all))->toBeGreaterThan(60)
        ->and($grouped)->toContain('post_message', 'note', 'put_on_hold', 'approve_resolution', 'add_party', 'category', 'add_task');
});

it('still finds an action under More actions by its name, and runs it', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('note')
        ->callAction('note', data: ['body' => 'Synthetic: a note from More actions.', 'language' => 'en'])
        ->assertHasNoActionErrors()
        ->assertSee('Synthetic: a note from More actions.');
});

it('marks the public thread and the internal notes, each with its button where the person may write', function () {
    $html = cwlHtml($this->officer, $this->case);

    expect($html)->toContain('PUBLIC: the citizen reads every message here.')
        ->toContain('INTERNAL: never shown to the citizen.')
        ->toContain('wire:click="mountAction(\'post_message\')"')
        ->toContain('wire:click="mountAction(\'note\')"')
        // Each banner sits in its own section: the public one before the notes' heading.
        ->and(strpos($html, 'PUBLIC: the citizen reads every message here.'))->toBeLessThan(strpos($html, 'INTERNAL: never shown to the citizen.'));

    // An appellate officer reads the thread but does not write in it.
    DB::statement('RESET ROLE');
    $appellate = cwlStaff('appellate.cwl@gms.invalid', 'appellate_officer', $this->office);
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($appellate);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);
    expect($page->instance()->canWriteToCitizen())->toBeFalse();
    $page->assertActionHidden('post_message')
        ->assertDontSeeHtml('wire:click="mountAction(\'post_message\')"')
        ->assertSee('PUBLIC: the citizen reads every message here.');
});

/*
| Part 3: the Evidence tab's Open button and chain of custody, the Related
| tab's Merge and Link buttons with the number filled in, the audit
| trail's short hash (screens C05d, C05e, C05g).
*/

/** An evidence row on the case, uploaded $minutes ago by $staff (null: the citizen); no file is stored. */
function cwlEvidence(string $case, string $content, ?StaffUser $staff, int $minutes, bool $clean): string
{
    DB::statement('RESET ROLE');
    $at = now()->subMinutes($minutes);
    $id = (string) DB::scalar(
        "INSERT INTO evidence.evidence_items (case_id, kind, object_key, filename_enc, mime_type, size_bytes, sha256, key_id, wrapped_dek, created_at)
         VALUES (?, 'file', ?, 'p2v1.synthetic-cwl-filename', 'image/png', 900, decode(?, 'hex'), 'evidence-kek', 'synthetic-wrapped-key', ?) RETURNING id",
        [$case, hash('sha256', 'key '.$content), hash('sha256', $content), $at],
    );
    DB::insert(
        "INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id, occurred_at) VALUES (?, 'uploaded', ?, ?, ?)",
        [$id, $staff === null ? 'citizen' : 'staff', $staff?->id, $at],
    );
    DB::update(
        'UPDATE evidence.evidence_items SET scan_status = ? WHERE id = ?',
        [$clean ? 'clean' : 'quarantined', $id],
    );
    DB::insert(
        "INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, occurred_at) VALUES (?, 'scanned', 'system', ?)",
        [$id, $at->addMinute()],
    );
    DB::statement('SET ROLE gms_staff');

    return $id;
}

it('gives each item that can be opened its own Open button, and shows every item\'s chain of custody', function () {
    $photo = cwlEvidence($this->case, 'cwl photo', null, 30, true);
    $bad = cwlEvidence($this->case, 'cwl bad', $this->officer, 20, false);
    DB::statement('RESET ROLE');
    DB::insert(
        "INSERT INTO evidence.custody_events (evidence_id, event, actor_kind, actor_staff_id, reason, occurred_at) VALUES (?, 'viewed', 'staff', ?, 'investigation', ?)",
        [$photo, $this->officer->id, now()->subMinutes(10)],
    );
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);

    $page = Livewire::test(CasePage::class, ['case' => $this->case]);
    $custody = $page->instance()->custody();

    expect(array_keys($custody))->toEqualCanonicalizing([$photo, $bad])
        ->and(array_column($custody[$photo], 'what'))->toBe(['Added', 'Scanned for malware', 'Safe copy opened (investigation)'])
        ->and(array_column($custody[$photo], 'who'))->toBe(['the citizen', 'the system', 'Staff officer.cwl@gms.invalid'])
        ->and(array_column($custody[$bad], 'who'))->toBe(['Staff officer.cwl@gms.invalid', 'the system'])
        ->and($custody[$photo][0]['at'])->toBeString()->not->toBe('');

    $page->assertSeeInOrder(['Evidence', 'Open this item', 'Chain of custody: 3 events', 'Added', 'Scanned for malware', 'Safe copy opened (investigation)', 'Chain of custody: 2 events', 'Internal notes']);

    $html = cwlHtml($this->officer, $this->case);
    expect(substr_count($html, 'Open this item'))->toBe(1)
        ->and($html)->toContain("mountAction('open_evidence', { item: '".$photo."' })")
        ->not->toContain("mountAction('open_evidence', { item: '".$bad."' })")
        ->toContain('<details class="console-case-custody">')
        ->not->toContain('synthetic-cwl-filename');

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->mountAction('open_evidence', ['item' => $photo])
        ->assertActionDataSet(['item' => $photo, 'copy' => 'safe']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->mountAction('open_evidence')
        ->assertActionDataSet(['item' => null, 'copy' => 'safe']);
});

it('shows no custody of an item on a case the person cannot open', function () {
    $elsewhere = (string) cwlAsOwner(fn () => DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CWL-B', 'Synthetic Office Cwl B') RETURNING id"));
    $far = cwlAsOwner(fn () => cwlStaff('far.cwl@gms.invalid', 'case_officer', $elsewhere));
    cwlEvidence($this->case, 'cwl hidden', null, 5, true);

    expect(app(ListEvidenceCustody::class)->handle($far, $this->case))->toBe([]);
});

it('puts Merge and Link buttons on a suspected duplicate, with its number filled in, for those who may use them', function () {
    $supervisor = cwlAsOwner(fn () => cwlStaff('supervisor.cwl@gms.invalid', 'supervisor', $this->office));
    $original = cwlAsOwner(fn () => cwlCase('GMS-2019-117902', 'investigation', $this->office, $this->officer));
    cwlAsOwner(fn () => DB::insert(
        "INSERT INTO cases.duplicate_suspicions (case_id, original_case_id, reason, marked_by, marked_role) VALUES (?, ?, 'Synthetic: the same filer text.', ?, 'case_officer')",
        [$this->case, $original, $this->officer->id],
    ));

    // The supervisor may merge this case into the other, and link them.
    $this->actingAs($supervisor);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);
    expect($page->instance()->canMergeCase())->toBeTrue()
        ->and($page->instance()->canLinkCase())->toBeTrue()
        ->and($page->instance()->duplicates()[0]['merge_into'])->toBeTrue();
    $page->assertSeeInOrder(['Suspected duplicates', 'GMS-2019-117902', 'Merge into it', 'Link']);
    $page->mountAction('merge_case', ['reference' => 'GMS-2019-117902'])->assertActionDataSet(['primary' => 'GMS-2019-117902']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->mountAction('link_case', ['reference' => 'GMS-2019-117902'])
        ->assertActionDataSet(['other' => 'GMS-2019-117902']);
    $html = cwlHtml($supervisor, $this->case);
    expect($html)->toContain("mountAction('merge_case', { reference: 'GMS-2019-117902' })")
        ->toContain("mountAction('link_case', { reference: 'GMS-2019-117902' })");

    // On the other case, this one may duplicate it: link, but merge from this case only.
    $other = cwlHtml($supervisor, $original);
    expect($other)->toContain("mountAction('link_case', { reference: 'GMS-2019-117901' })")
        ->not->toContain("mountAction('merge_case', { reference:");

    // The case officer may do neither, and gets no buttons.
    $this->actingAs($this->officer);
    $html = Livewire::test(CasePage::class, ['case' => $this->case])->html();
    expect($html)->toContain('GMS-2019-117902')
        ->not->toContain('Merge into it')
        ->not->toContain('Merge or link')
        ->not->toContain("mountAction('link_case', { reference:");
});

it('shows each audit event\'s chain hash, short: its first and last four hex digits', function () {
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);
    $events = $page->instance()->auditTrail()['events'];

    $hashes = cwlAsOwner(fn () => DB::select("SELECT encode(hash, 'hex') AS hash FROM audit.events WHERE case_id = ? ORDER BY id DESC", [$this->case]));
    expect($events)->not->toBe([])
        ->and(count($events))->toBe(count($hashes));
    foreach ($events as $i => $event) {
        expect($event['hash'])->toMatch('/^[0-9a-f]{4}…[0-9a-f]{4}$/')
            ->toBe(substr($hashes[$i]->hash, 0, 4).'…'.substr($hashes[$i]->hash, -4));
    }
    $page->assertSeeInOrder(['Audit trail', 'Hash', $events[0]['hash']]);
});

/*
| Part 4: the woreda and kebele after the office, the incident date, and
| the header's dates in both calendars (issue #1183).
*/

it('puts the woreda and kebele after the office, and the incident date under it, in both calendars', function () {
    $this->actingAs($this->officer);
    $head = Livewire::test(CasePage::class, ['case' => $this->case])->instance()->head();
    expect($head['place'])->toBeNull()->and($head['incident'])->toBeNull();
    expect(cwlHtml($this->officer, $this->case))->toContain('<p class="console-case-office">Synthetic Office Cwl</p>')
        ->not->toContain('console-case-incident');

    cwlAsOwner(function () {
        $woreda = (string) DB::scalar("INSERT INTO directory.woredas (code, name, kind) VALUES ('W-CWL', 'Synthetic Woreda Cwl', 'urban') RETURNING id");
        $kebele = (string) DB::scalar("INSERT INTO directory.kebeles (woreda_id, code, name) VALUES (?, 'K-CWL', 'Synthetic Kebele 04') RETURNING id", [$woreda]);
        DB::update("UPDATE cases.cases SET woreda_id = ?, kebele_id = ?, incident_date = '2026-11-20' WHERE id = ?", [$woreda, $kebele, $this->case]);
    });

    $head = Livewire::test(CasePage::class, ['case' => $this->case])->instance()->head();
    expect($head['office'])->toBe('Synthetic Office Cwl')
        ->and($head['place'])->toBe('Synthetic Woreda Cwl · Synthetic Kebele 04')
        ->and($head['incident'])->toBe('Happened on Hidar 11, 2019 EC (20 Nov 2026)');
    expect(cwlHtml($this->officer, $this->case))
        ->toContain('<p class="console-case-office">Synthetic Office Cwl<span class="console-case-place"> · Synthetic Woreda Cwl · Synthetic Kebele 04</span></p>')
        ->toContain('<p class="console-case-incident">Happened on Hidar 11, 2019 EC (20 Nov 2026)</p>');

    // A woreda without a kebele shows the woreda alone.
    cwlAsOwner(fn () => DB::update('UPDATE cases.cases SET kebele_id = NULL WHERE id = ?', [$this->case]));
    expect(Livewire::test(CasePage::class, ['case' => $this->case])->instance()->head()['place'])->toBe('Synthetic Woreda Cwl');
});

it('reads the place only of a case the person may see', function () {
    $elsewhere = (string) cwlAsOwner(fn () => DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CWL-C', 'Synthetic Office Cwl C') RETURNING id"));
    $far = cwlAsOwner(fn () => cwlStaff('far.place.cwl@gms.invalid', 'case_officer', $elsewhere));

    expect(fn () => app(ShowCasePlace::class)->handle($far, $this->case))->toThrow(CaseNotFound::class)
        ->and(app(ShowCasePlace::class)->handle($this->officer, $this->case))->toBe(['woreda' => null, 'kebele' => null, 'incident_date' => null]);
});

it('gives the receipt and the clocks\' due times in both calendars, Ethiopian first', function () {
    expect(cwlBoth('2026-12-26T05:14:00Z'))->toBe('Tahsas 17, 2019 EC (26 Dec 2026), 08:14');
});
