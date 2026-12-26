<?php

use App\Domain\Cases\CaseState;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\SearchPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Url;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C04 search page (issue #456), over SearchCases (#242). Fixtures by
| the test superuser; the site itself as gms_staff, so RLS and the
| exclusion set apply. Synthetic staff, offices, cases and descriptions.
*/

/** A staff member who can sign in, with one role in force in $office, or for the region. */
function srpStaff(string $email, string $role, ?string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-srp';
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

/** A case of $office, or of none yet, with an English description, in $state. */
function srpCase(string $reference, string $description, ?string $office, string $state = 'registered'): string
{
    $id = test()->case($reference, $office);
    DB::update("UPDATE cases.cases SET description = ?, description_language = 'en' WHERE id = ?", [$description, $id]);
    if ($state !== 'registered') {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $id]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    }

    return $id;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Srp');
    $this->approver = $this->staff('Approver Srp');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SRP-A', 'Synthetic Office Srp') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SRP-B', 'Synthetic Office Srp B') RETURNING id");
    $this->officer = srpStaff('officer.srp@gms.invalid', 'case_officer', $this->office);
    $this->auditor = srpStaff('auditor.srp@gms.invalid', 'auditor', $this->office);

    $this->water = srpCase('HR-2026-SRP01', 'The water supply in our kebele has been cut for three weeks.', $this->office);
    $this->power = srpCase('HR-2026-SRP02', 'No electricity at the health post since the storm.', $this->office);
    $this->mention = srpCase('HR-2026-SRP03', 'Someone wrote hr-2026-srp02 in this description.', $this->office);
    $this->triaged = srpCase('HR-2026-SRP04', 'The water pipes at the school are broken.', $this->office, 'triage');
    srpCase('HR-2026-SRP09', 'The water tank of another office leaks.', $this->otherOffice);
    $this->filed = (string) DB::scalar(
        "SELECT to_char(created_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') FROM cases.cases WHERE id = ?",
        [$this->power],
    );

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for every case role, not for an auditor', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return SearchPage::canAccess();
    })->call($this);

    expect([$who($this->officer), $who($this->auditor)])->toBe([true, false]);
});

it('serves the page to an officer', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/search')->assertOk()->assertSee('Search cases');
});

it('refuses the page over HTTP to an auditor', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->auditor)->get('/search')->assertForbidden();
});

it('finds a case by its reference ahead of a text match, with what matched, its office and when it was filed', function () {
    $this->actingAs($this->officer);

    Livewire::test(SearchPage::class)
        ->searchTable('  hr-2026-srp02 ')
        ->assertSeeInOrder(['HR-2026-SRP02', 'HR-2026-SRP03'])
        ->assertDontSee('HR-2026-SRP01')
        ->assertTableColumnFormattedStateSet('reference', 'HR-2026-SRP02', $this->power)
        ->assertTableColumnFormattedStateSet('matched', 'Reference', $this->power)
        ->assertTableColumnFormattedStateSet('matched', 'Description', $this->mention)
        ->assertTableColumnFormattedStateSet('state', 'Registered', $this->power)
        ->assertTableColumnFormattedStateSet('lead_office_name', 'Synthetic Office Srp', $this->power)
        ->assertTableColumnFormattedStateSet('created_at', $this->filed, $this->power)
        ->assertDontSee('No electricity');
});

it('finds words from the description, only in the cases the person may see', function () {
    $this->actingAs($this->officer);

    Livewire::test(SearchPage::class)
        ->searchTable('water')
        ->assertSee('HR-2026-SRP01')
        ->assertSee('HR-2026-SRP04')
        ->assertDontSee('HR-2026-SRP09')
        ->assertDontSee('HR-2026-SRP02')
        ->assertTableColumnFormattedStateSet('state', 'Triage', $this->triaged);
});

it('shows a regional searcher a case with no lead office yet, and every hit up to the limit', function () {
    (function () {
        DB::statement('RESET ROLE');
        $this->regional = srpStaff('regional.srp@gms.invalid', 'supervisor', null);
        srpCase('HR-2026-SRP05', 'Water was promised at the new kebele office.', null);
        DB::statement('SET ROLE gms_staff');
    })->call($this);
    $this->actingAs($this->regional);

    $page = Livewire::test(SearchPage::class)
        ->searchTable('water')
        ->assertSee('HR-2026-SRP01')
        ->assertSee('HR-2026-SRP04')
        ->assertSee('HR-2026-SRP05')
        ->assertSee('HR-2026-SRP09')
        ->assertSee('No lead office yet');

    expect($page->instance()->getTable()->isSearchable())->toBeTrue()
        ->and($page->instance()->getTable()->getColumn('lead_office_name')?->getPlaceholder())->toBe('No lead office yet');
});

it('narrows the hits to one state', function () {
    $this->actingAs($this->officer);

    $page = Livewire::test(SearchPage::class)
        ->searchTable('water')
        ->filterTable('state', 'triage')
        ->assertSee('HR-2026-SRP04')
        ->assertDontSee('HR-2026-SRP01');

    expect($page->instance()->getTable()->getFilter('state')?->getOptions())->toBe([
        'registered' => 'Registered', 'triage' => 'Triage', 'assigned' => 'Assigned', 'investigation' => 'Investigation',
        'awaiting_citizen' => 'Awaiting citizen', 'on_hold' => 'On hold', 'pending_approval' => 'Pending approval',
        'resolved' => 'Resolved', 'appeal' => 'Appeal', 'closed' => 'Closed',
    ]);
});

it('says what to type, and when nothing matches', function () {
    $this->actingAs($this->officer);

    Livewire::test(SearchPage::class)
        ->assertSee('Type a reference, or at least 2 characters of the description.')
        ->searchTable('w')
        ->assertSee('Type a reference, or at least 2 characters of the description.')
        ->assertDontSee('HR-2026-SRP01')
        ->searchTable(str_repeat('water ', 34))
        ->assertSee('A search is at most 200 characters.')
        ->assertDontSee('HR-2026-SRP01')
        ->searchTable('zzqqxxyy')
        ->assertSee('No case you may see matches.');
});

it('takes a search of 2 to 200 characters, trimmed, and a filter state only when it is a state', function () {
    expect([SearchPage::query(null), SearchPage::query(' a '), SearchPage::query(' ab '), SearchPage::query(str_repeat('a', 200)), SearchPage::query(str_repeat('a', 201))])
        ->toBe([null, null, 'ab', str_repeat('a', 200), null])
        ->and(SearchPage::query(str_repeat('ሀ', 200)))->toBe(str_repeat('ሀ', 200))
        ->and(SearchPage::emptyHeading(' a '))->toBe('Type a reference, or at least 2 characters of the description.')
        ->and(SearchPage::emptyHeading('ab'))->toBe('No case you may see matches.')
        ->and(SearchPage::emptyHeading(str_repeat('a', 200)))->toBe('No case you may see matches.')
        ->and(SearchPage::emptyHeading(str_repeat('a', 201)))->toBe('A search is at most 200 characters.')
        ->and(SearchPage::state(['state' => ['value' => 'triage']]))->toBe('triage')
        ->and(SearchPage::state(['state' => ['value' => 'nonsense']]))->toBeNull()
        ->and(SearchPage::state(['state' => 'triage']))->toBeNull()
        ->and(SearchPage::state(null))->toBeNull()
        ->and(array_keys(SearchPage::states()))->toBe(array_map(fn (CaseState $s): string => $s->value, CaseState::cases()))
        ->and(SearchPage::matches())->toBe(['reference' => 'Reference', 'description' => 'Description']);
});

it('runs at most the searches a minute each person has, then says to wait (Q204)', function () {
    config(['gms.rate_limits.staff_search_per_minute' => 3]);
    DB::statement('RESET ROLE');
    $other = srpStaff('other.srp@gms.invalid', 'case_officer', $this->office);
    DB::statement('SET ROLE gms_staff');
    RateLimiter::clear(SearchPage::rateKey($this->officer));
    RateLimiter::clear(SearchPage::rateKey($other));
    $this->actingAs($this->officer);

    $page = Livewire::test(SearchPage::class)
        ->searchTable('w')
        ->searchTable('water')
        ->assertSee('HR-2026-SRP01')
        ->searchTable('electricity')
        ->assertSee('HR-2026-SRP02')
        ->searchTable('pipes')
        ->assertSee('HR-2026-SRP04');
    expect(RateLimiter::attempts(SearchPage::rateKey($this->officer)))->toBe(3);

    $page->searchTable('water tank')
        ->assertDontSee('HR-2026-SRP01')
        ->assertSee('You have searched many times this minute. Wait a moment, then search again.');
    expect(RateLimiter::attempts(SearchPage::rateKey($this->officer)))->toBe(3);

    $this->actingAs($other);
    Livewire::test(SearchPage::class)->searchTable('water')->assertSee('HR-2026-SRP01');

    RateLimiter::clear(SearchPage::rateKey($this->officer));
    RateLimiter::clear(SearchPage::rateKey($other));
});

it('says when the database stopped a search that took too long (Q204)', function () {
    DB::statement('RESET ROLE');
    DB::unprepared(<<<'SQL'
        CREATE OR REPLACE FUNCTION cases.search_cases(p_query text, p_state text, p_office_id uuid, p_limit integer,
                                                      p_filed_from date DEFAULT NULL, p_filed_to date DEFAULT NULL)
        RETURNS TABLE (id uuid, reference text, state text, lead_office_id uuid, created_at timestamptz, matched text, rank real)
        LANGUAGE plpgsql VOLATILE
        SET search_path = pg_catalog, pg_temp
        AS $$ BEGIN PERFORM pg_sleep(3); END $$
        SQL);
    DB::statement('SET ROLE gms_staff');
    config(['gms.search.timeout_ms' => 200]);
    RateLimiter::clear(SearchPage::rateKey($this->officer));
    $this->actingAs($this->officer);

    Livewire::test(SearchPage::class)
        ->searchTable('water')
        ->assertDontSee('HR-2026-SRP01')
        ->assertSee('This search took too long and was stopped. Add more words, or choose a state.');

    RateLimiter::clear(SearchPage::rateKey($this->officer));
    expect(SearchPage::emptyHeading('water', 'too_many'))->toBe('You have searched many times this minute. Wait a moment, then search again.')
        ->and(SearchPage::emptyHeading('w', 'too_many'))->toBe('Type a reference, or at least 2 characters of the description.')
        ->and(SearchPage::emptyHeading('water', 'timed_out'))->toBe('This search took too long and was stopped. Add more words, or choose a state.');
});

it('offers the offices the person\'s scope covers, and narrows the hits to one (issue #1209)', function () {
    (function () {
        DB::statement('RESET ROLE');
        $this->regional = srpStaff('regional.srp@gms.invalid', 'supervisor', null);
        DB::insert("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-SRP-Z', 'Synthetic Office Srp closed', false)");
        DB::statement('SET ROLE gms_staff');
    })->call($this);
    RateLimiter::clear(SearchPage::rateKey($this->officer));
    RateLimiter::clear(SearchPage::rateKey($this->regional));

    $this->actingAs($this->officer);
    $page = Livewire::test(SearchPage::class)
        ->searchTable('water')
        ->filterTable('office', $this->otherOffice)
        ->assertSee('HR-2026-SRP01');
    expect($page->instance()->getTable()->getFilter('office')?->getOptions())->toBe([$this->office => 'OFF-SRP-A · Synthetic Office Srp']);

    $this->actingAs($this->regional);
    $page = Livewire::test(SearchPage::class)
        ->searchTable('water')
        ->filterTable('office', $this->otherOffice)
        ->assertSee('HR-2026-SRP09')
        ->assertDontSee('HR-2026-SRP01')
        ->assertDontSee('HR-2026-SRP04');
    expect($page->instance()->getTable()->getFilter('office')?->getOptions())->toBe([
        $this->office => 'OFF-SRP-A · Synthetic Office Srp',
        $this->otherOffice => 'OFF-SRP-B · Synthetic Office Srp B',
    ]);

    RateLimiter::clear(SearchPage::rateKey($this->officer));
    RateLimiter::clear(SearchPage::rateKey($this->regional));
});

it('narrows the hits to the days the case was filed, and says when the days are the wrong way round (issue #1209)', function () {
    (function () {
        DB::statement('RESET ROLE');
        // 21:30 UTC on 30 November is 1 December in Addis Ababa.
        DB::update("UPDATE cases.cases SET created_at = '2026-11-30 21:30:00+00' WHERE id = ?", [$this->water]);
        DB::statement('SET ROLE gms_staff');
    })->call($this);
    RateLimiter::clear(SearchPage::rateKey($this->officer));
    $this->actingAs($this->officer);

    Livewire::test(SearchPage::class)
        ->searchTable('water')
        ->filterTable('filed', ['from' => '2026-12-01', 'to' => '2026-12-01'])
        ->assertSee('HR-2026-SRP01')
        ->assertDontSee('HR-2026-SRP04')
        ->assertSee('Filed from 2026-12-01')
        ->filterTable('filed', ['from' => '2026-12-02', 'to' => '2026-12-01'])
        ->assertDontSee('HR-2026-SRP01')
        ->assertSee('The first filing day is after the last. Change the days.');

    expect(SearchPage::day(['filed' => ['from' => '2026-12-01']], 'from'))->toBe('2026-12-01')
        ->and(SearchPage::day(['filed' => ['from' => '2026-02-30']], 'from'))->toBeNull()
        ->and(SearchPage::day(['filed' => ['from' => '1 December']], 'from'))->toBeNull()
        ->and(SearchPage::day(['filed' => 'x'], 'from'))->toBeNull()
        ->and(SearchPage::day(null, 'to'))->toBeNull()
        ->and(array_map(fn ($chip) => $chip->getLabel(), SearchPage::filedIndicators(['from' => '2026-12-01', 'to' => '2026-12-05'])))
        ->toBe(['Filed from 2026-12-01', 'Filed to 2026-12-05'])
        ->and(SearchPage::filedIndicators(['from' => null, 'to' => 'soon']))->toBe([])
        ->and(SearchPage::office(['office' => ['value' => 'a']], ['a', 'b']))->toBe('a')
        ->and(SearchPage::office(['office' => ['value' => 'c']], ['a', 'b']))->toBeNull()
        ->and(SearchPage::office(null, ['a']))->toBeNull();

    RateLimiter::clear(SearchPage::rateKey($this->officer));
});

it('shows each hit\'s state as a coloured badge, as on the case page (issue #1209)', function () {
    RateLimiter::clear(SearchPage::rateKey($this->officer));
    $this->actingAs($this->officer);

    $page = Livewire::test(SearchPage::class)->searchTable('water');
    $column = $page->instance()->getTable()->getColumn('state');
    $record = $page->instance()->getTableRecord($this->triaged);

    expect($column?->isBadge())->toBeTrue()
        ->and(is_array($record) ? $column?->record($record)->getColor('triage') : null)->toBe(CasePage::stateColor('triage'))
        ->and([CasePage::stateColor('resolved'), CasePage::stateColor('closed'), CasePage::stateColor('appeal')])->toBe(['success', 'gray', 'danger']);

    RateLimiter::clear(SearchPage::rateKey($this->officer));
});

it('keeps the search words and the filters out of the address (issue #1209)', function () {
    StaffSession::start(session()->driver());
    RateLimiter::clear(SearchPage::rateKey($this->officer));

    $this->actingAs($this->officer)
        ->get('/search?tableSearch=water&search=water&tableFilters[state][value]=triage')
        ->assertOk()
        ->assertDontSee('HR-2026-SRP01')
        ->assertDontSee('HR-2026-SRP04')
        ->assertSee('Type a reference, or at least 2 characters of the description.');

    foreach (['tableSearch', 'tableFilters', 'tableDeferredFilters'] as $property) {
        expect((new ReflectionProperty(SearchPage::class, $property))->getAttributes(Url::class))->toBe([], $property);
    }
    expect(method_exists(SearchPage::class, 'queryString'))->toBeFalse();

    RateLimiter::clear(SearchPage::rateKey($this->officer));
});
