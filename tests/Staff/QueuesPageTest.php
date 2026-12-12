<?php

use App\Domain\Cases\CaseQueue;
use App\Filament\Pages\QueuesPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C03 queues page (issue #454), over ListQueue (#166). Fixtures by the
| test superuser; the site itself as gms_staff, so RLS and the exclusion
| set apply. Synthetic staff, offices and cases only.
*/

const QUP_OFFICE = '00000000-0000-7000-8000-0000000454a1';

/** A staff member who can sign in, with one role in force in $office, or for the region. */
function qupStaff(string $email, string $role, ?string $office = QUP_OFFICE): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-qup';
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

/** A case that entered $state $daysAgo days ago; with an office, assigned there, accepted by $officer if given. */
function qupCase(string $reference, string $state, int $daysAgo, ?string $office = QUP_OFFICE, ?StaffUser $officer = null): string
{
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $id = (string) DB::scalar(
        'INSERT INTO cases.cases (reference, lead_office_id, created_at, state_changed_at)
         VALUES (?, ?, now() - make_interval(days => ?), now() - make_interval(days => ?)) RETURNING id',
        [$reference, $office, $daysAgo + 1, $daysAgo],
    );
    DB::update('UPDATE cases.cases SET state = ?, state_changed_at = now() - make_interval(days => ?) WHERE id = ?', [$state, $daysAgo, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    if ($office !== null) {
        DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
        DB::insert(
            'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, CASE WHEN ? THEN clock_timestamp() END)',
            [$id, $office, $officer?->id, $officer !== null],
        );
    }

    return $id;
}

/** When the case entered its state, in Addis Ababa, as the page shows it. */
function qupSince(string $id): string
{
    return (string) DB::scalar(
        "SELECT to_char(state_changed_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD HH24:MI') FROM cases.cases WHERE id = ?",
        [$id],
    );
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Qup');
    $this->approver = $this->staff('Approver Qup');
    DB::insert("INSERT INTO directory.offices (id, code, name) VALUES (?, 'QUP-1', 'Synthetic Office Qup')", [QUP_OFFICE]);
    $this->officer = qupStaff('officer.qup@gms.invalid', 'case_officer');
    $this->triage = qupStaff('triage.qup@gms.invalid', 'triage_officer', null);
    $this->appellate = qupStaff('appellate.qup@gms.invalid', 'appellate_officer');
    $this->auditor = qupStaff('auditor.qup@gms.invalid', 'auditor');

    $this->older = qupCase('GMS-2019-454001', 'investigation', 10, officer: $this->officer);
    $this->newer = qupCase('GMS-2019-454002', 'investigation', 3, officer: $this->officer);
    $this->waiting = qupCase('GMS-2019-454003', 'assigned', 2);
    $this->fresh = qupCase('GMS-2019-454010', 'registered', 1, null);
    DB::update('UPDATE cases.cases SET escalation_level = 1 WHERE id = ?', [$this->older]);
    $this->since = ['older' => qupSince($this->older), 'waiting' => qupSince($this->waiting)];

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for every role that opens a queue tab', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return QueuesPage::canAccess();
    })->call($this);

    expect([$who($this->officer), $who($this->triage), $who($this->appellate), $who($this->auditor)])->toBe([true, true, true, false])
        ->and(QueuesPage::ROLES)->toBe(array_values(array_unique(array_merge(...array_map(fn (CaseQueue $q): array => $q->roles(), CaseQueue::cases())))));
});

it('serves the page to an officer', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/queues')->assertOk()->assertSee('Queues')->assertSee('GMS-2019-454001');
});

it('refuses the page over HTTP to an auditor', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->auditor)->get('/queues')->assertForbidden();
});

it('offers only the person\'s own queue tabs, the first chosen', function () {
    $this->actingAs($this->officer);

    $page = Livewire::test(QueuesPage::class)->assertSet('tableFilters.queue.value', 'my_cases');

    expect($page->instance()->getTable()->getPaginationPageOptions())->toBe([25, 50, 100])
        ->and($page->instance()->getTable()->getFilter('queue')?->getOptions())->toBe([
            'my_cases' => 'My cases',
            'not_accepted' => 'Not accepted',
            'awaiting_citizen' => 'Awaiting citizen',
            'on_hold_review_due' => 'On hold, review due',
            'at_risk_or_breached' => 'At risk or breached',
        ]);
});

it('lists the cases of the queue, longest-waiting first, with the state, office, level and since when', function () {
    $this->actingAs($this->officer);

    $page = Livewire::test(QueuesPage::class)
        ->assertSeeInOrder(['GMS-2019-454001', 'GMS-2019-454002'])
        ->assertDontSee('GMS-2019-454003')
        ->assertTableColumnFormattedStateSet('reference', 'GMS-2019-454001', $this->older)
        ->assertTableColumnFormattedStateSet('state', 'Investigation', $this->older)
        ->assertTableColumnFormattedStateSet('lead_office_name', 'Synthetic Office Qup', $this->older)
        ->assertTableColumnFormattedStateSet('escalation_level', 'L1', $this->older)
        ->assertTableColumnFormattedStateSet('escalation_level', 'L0', $this->newer)
        ->assertTableColumnFormattedStateSet('since', $this->since['older'], $this->older);

    $color = function (string $id) use ($page): mixed {
        $record = $page->instance()->getTableRecord($id);
        $column = $page->instance()->getTable()->getColumn('escalation_level');

        return is_array($record) ? $column?->record($record)->getColor($record['escalation_level']) : null;
    };
    expect([$color($this->older), $color($this->newer)])->toBe(['warning', 'gray']);
});

it('shows another of the person\'s tabs when chosen', function () {
    $this->actingAs($this->officer);

    Livewire::test(QueuesPage::class)
        ->filterTable('queue', 'not_accepted')
        ->assertSee('GMS-2019-454003')
        ->assertDontSee('GMS-2019-454001')
        ->assertTableColumnFormattedStateSet('state', 'Assigned', $this->waiting)
        ->assertTableColumnFormattedStateSet('since', $this->since['waiting'], $this->waiting);
});

it('keeps to the person\'s own tabs, whatever the filter is sent', function () {
    $this->actingAs($this->officer);

    Livewire::test(QueuesPage::class)
        ->filterTable('queue', 'triage')
        ->assertSee('GMS-2019-454001')
        ->assertDontSee('GMS-2019-454010');
});

it('shows a triage officer the new cases, and says so when a tab is empty', function () {
    $this->actingAs($this->triage);

    Livewire::test(QueuesPage::class)
        ->assertSet('tableFilters.queue.value', 'triage')
        ->assertSee('GMS-2019-454010')
        ->assertSee('No lead office yet')
        ->assertTableColumnFormattedStateSet('state', 'Registered', $this->fresh)
        ->filterTable('queue', 'suspected_spam')
        ->assertDontSee('GMS-2019-454010')
        ->assertSee('No case is in this queue.');
});

it('reads the queue a page at a time', function () {
    (function () {
        DB::statement('RESET ROLE');
        foreach (range(1, 26) as $n) {
            qupCase(sprintf('GMS-2019-4545%02d', $n), 'registered', 100 - $n, null);
        }
        DB::statement('SET ROLE gms_staff');
    })();
    $this->actingAs($this->triage);

    Livewire::test(QueuesPage::class)
        ->assertSee('GMS-2019-454501')
        ->assertSee('GMS-2019-454525')
        ->assertDontSee('GMS-2019-454526')
        ->call('gotoPage', 2)
        ->assertSee('GMS-2019-454526')
        ->assertSee('GMS-2019-454010')
        ->assertDontSee('GMS-2019-454525')
        ->set('tableRecordsPerPage', 50)
        ->call('gotoPage', 1)
        ->assertSee('GMS-2019-454501')
        ->assertSee('GMS-2019-454010');
});

it('reads the chosen tab only when it is the person\'s', function () {
    expect(QueuesPage::queue(null, ['my_cases', 'not_accepted']))->toBe('my_cases')
        ->and(QueuesPage::queue(['queue' => ['value' => 'not_accepted']], ['my_cases', 'not_accepted']))->toBe('not_accepted')
        ->and(QueuesPage::queue(['queue' => ['value' => 'triage']], ['my_cases', 'not_accepted']))->toBe('my_cases')
        ->and(QueuesPage::queue(['queue' => 'not_accepted'], ['my_cases', 'not_accepted']))->toBe('my_cases')
        ->and(fn () => QueuesPage::queue(null, []))->toThrow(LogicException::class, 'No queue tab is open to this person.');

    expect([QueuesPage::levelColor(0), QueuesPage::levelColor(1), QueuesPage::levelColor(3)])->toBe(['gray', 'warning', 'warning']);
});
