<?php

use App\Filament\Pages\HelpRequestsPage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The help requests page for the office asked (FM-042; issue #528; Q132),
| over OfficeHelp::inbox, answer and decline (#344). Fixtures by the test
| superuser; the page itself as gms_staff, so RLS and the rules apply.
| Synthetic staff, offices, cases and questions only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function hibStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-hib';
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

/** A request from the lead office to $to, asked $askedDaysAgo days ago, due in $dueIn days, and closed as $status unless open. */
function hibRequest(string $to, string $question, string $status, int $askedDaysAgo, int $dueIn, int $closedDaysAgo = 0, ?string $reply = null, ?string $case = null): string
{
    $closed = $status !== 'open';

    return (string) DB::scalar(
        "INSERT INTO cases.help_requests (case_id, from_office_id, to_office_id, question, due_on, status, reply,
                                          asked_by, asked_role, asked_at, closed_by, closed_role, closed_at)
         VALUES (?, ?, ?, ?, (now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::int, ?, ?, ?, 'case_officer',
                 now() - make_interval(days => ?), ?, ?, CASE WHEN ? THEN now() - make_interval(days => ?) END)
         RETURNING id",
        [
            $case ?? test()->case, test()->office, $to, $question, $dueIn, $status, $reply,
            test()->asker->id, $askedDaysAgo, $closed ? test()->asker->id : null, $closed ? 'case_officer' : null, $closed, $closedDaysAgo,
        ],
    );
}

/** Runs $read as the test superuser and goes back to gms_staff. */
function hibAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** A day counted from today in Addis Ababa, as Y-m-d. */
function hibDay(int $days): string
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay()->addDays($days)->toDateString();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Hib');
    $this->approver = $this->staff('Approver Hib');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HIB-A', 'Synthetic lead office Hib') RETURNING id");
    $this->helperOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HIB-B', 'Synthetic helping office Hib') RETURNING id");
    $this->thirdOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HIB-C', 'Synthetic third office Hib') RETURNING id");

    $this->asker = hibStaff('asker.hib@gms.invalid', 'case_officer', $this->office);
    $this->helper = hibStaff('helper.hib@gms.invalid', 'case_officer', $this->helperOffice);
    $this->head = hibStaff('head.hib@gms.invalid', 'office_head', $this->helperOffice);
    $this->triage = hibStaff('triage.hib@gms.invalid', 'triage_officer', $this->helperOffice);

    $this->case = $this->case('GMS-2019-528001', $this->office);
    $this->second = $this->case('GMS-2019-528002', $this->office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id IN (?, ?)", [$this->case, $this->second]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    $this->answered = hibRequest($this->thirdOffice, 'Synthetic: a question already answered?', 'answered', 9, 2, 3, 'Synthetic: yes, it was answered.');
    $this->withdrawn = hibRequest($this->helperOffice, 'Synthetic: a question no longer needed?', 'withdrawn', 8, 2, 1, 'Synthetic: found it ourselves.');
    $this->declined = hibRequest($this->helperOffice, 'Synthetic: a question declined earlier?', 'declined', 7, 2, 2, 'Synthetic: not our records.');
    $this->open = hibRequest($this->helperOffice, 'Synthetic: does your office hold the 2025 land register?', 'open', 6, 4);
    $this->overdue = hibRequest($this->helperOffice, 'Synthetic: who signed the 2024 permit?', 'open', 5, -1, case: $this->second);
    hibRequest($this->thirdOffice, 'Synthetic: a question for another office?', 'open', 4, 3);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for case officers, supervisors and office heads', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return HelpRequestsPage::canAccess();
    })->call($this);

    expect([$who($this->helper), $who($this->head), $who($this->triage)])->toBe([true, true, false]);

    StaffSession::start(session()->driver());
    $this->actingAs($this->helper)->get('/help-requests')->assertOk()->assertSee('Help requests')->assertSee('Synthetic: who signed the 2024 permit?');
});

it('refuses the page over HTTP to a triage officer', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->triage)->get('/help-requests')->assertForbidden();
});

it('lists the requests to the person\'s offices, open first by due day, then closed, most recently closed first, and never the case', function () {
    expect([HelpRequestsPage::status('open', true), HelpRequestsPage::status('open', false), HelpRequestsPage::status('answered', false), HelpRequestsPage::status('declined', false), HelpRequestsPage::status('withdrawn', false)])
        ->toBe(['Overdue', 'Open', 'Answered', 'Declined', 'Withdrawn']);

    $this->actingAs($this->helper);
    $asked = hibAsOwner(fn () => MyWorkPage::time((string) DB::scalar('SELECT asked_at FROM cases.help_requests WHERE id = ?', [$this->overdue])));

    Livewire::test(HelpRequestsPage::class)
        ->assertSeeInOrder([
            'You read the question, the office that asked and the due day, never the case.',
            'Synthetic: who signed the 2024 permit?', 'From Synthetic lead office Hib, '.$asked, 'Synthetic helping office Hib', hibDay(-1), 'Overdue',
            'Synthetic: does your office hold the 2025 land register?', hibDay(4), 'Open',
            'Synthetic: a question no longer needed?', 'Withdrawn', 'Synthetic: found it ourselves.',
            'Synthetic: a question declined earlier?', 'Declined', 'Synthetic: not our records.',
        ])
        ->assertDontSee('Synthetic: a question for another office?')
        ->assertDontSee('Synthetic: a question already answered?')
        ->assertDontSee('GMS-2019-528001')
        ->assertDontSee('GMS-2019-528002')
        ->assertTableActionVisible('answer', $this->open)
        ->assertTableActionVisible('answer', $this->overdue)
        ->assertTableActionHidden('answer', $this->declined)
        ->assertTableActionHidden('decline', $this->open);

    $this->actingAs($this->head);
    Livewire::test(HelpRequestsPage::class)
        ->assertTableActionVisible('decline', $this->open)
        ->assertTableActionHidden('decline', $this->withdrawn);
});

it('answers an open request', function () {
    $this->actingAs($this->helper);

    $try = fn (array $data) => Livewire::test(HelpRequestsPage::class)->callTableAction('answer', $this->open, [...['answer' => 'Synthetic: yes, we hold it.'], ...$data]);

    $try(['answer' => ''])->assertHasTableActionErrors(['answer' => 'required']);
    $try(['answer' => 'No'])->assertHasTableActionErrors(['answer' => 'min']);
    $try(['answer' => str_repeat('a', 2001)])->assertHasTableActionErrors(['answer' => 'max']);
    expect(hibAsOwner(fn () => DB::scalar('SELECT status FROM cases.help_requests WHERE id = ?', [$this->open])))->toBe('open');

    Livewire::test(HelpRequestsPage::class)
        ->assertTableActionExists('answer', fn (Action $action) => $action->getModalDescription() === 'The office that asked reads your answer on the case. Answering is final.', $this->open)
        ->callTableAction('answer', $this->open, ['answer' => 'Synthetic: yes, we hold it.'])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Saved')
        ->assertTableActionHidden('answer', $this->open);

    expect(hibAsOwner(fn () => DB::select('SELECT status, reply, closed_by, closed_role FROM cases.help_requests WHERE id = ?', [$this->open])))
        ->toEqual([(object) ['status' => 'answered', 'reply' => 'Synthetic: yes, we hold it.', 'closed_by' => $this->helper->id, 'closed_role' => 'case_officer']]);
});

it('lets the office head decline an open request with a reason', function () {
    $this->actingAs($this->head);

    $try = fn (array $data) => Livewire::test(HelpRequestsPage::class)->callTableAction('decline', $this->overdue, [...['reason' => 'Synthetic: we never issued that permit.'], ...$data]);

    $try(['reason' => ''])->assertHasTableActionErrors(['reason' => 'required']);
    $try(['reason' => 'No'])->assertHasTableActionErrors(['reason' => 'min']);
    $try(['reason' => str_repeat('a', 2001)])->assertHasTableActionErrors(['reason' => 'max']);

    Livewire::test(HelpRequestsPage::class)
        ->assertTableActionExists('decline', fn (Action $action) => $action->getModalDescription() === 'A supervisor or office head of the office asked declines a request, with a reason the office that asked reads. Declining is final.', $this->overdue)
        ->callTableAction('decline', $this->overdue, ['reason' => 'Synthetic: we never issued that permit.'])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Saved')
        ->assertTableActionHidden('decline', $this->overdue);

    expect(hibAsOwner(fn () => DB::select('SELECT status, reply, closed_by, closed_role FROM cases.help_requests WHERE id = ?', [$this->overdue])))
        ->toEqual([(object) ['status' => 'declined', 'reply' => 'Synthetic: we never issued that permit.', 'closed_by' => $this->head->id, 'closed_role' => 'office_head']]);
});

it('does not answer a request that was closed first', function () {
    $this->actingAs($this->helper);

    $page = Livewire::test(HelpRequestsPage::class)->mountTableAction('answer', $this->open);
    hibAsOwner(fn () => DB::update("UPDATE cases.help_requests SET status = 'withdrawn', reply = 'Synthetic: withdrawn first.', closed_by = ?, closed_role = 'case_officer', closed_at = now() WHERE id = ?", [$this->asker->id, $this->open]));

    $page->setTableActionData(['answer' => 'Synthetic: too late.'])
        ->callMountedTableAction()
        ->assertNotNotified('Saved')
        ->assertTableActionHidden('answer', $this->open);

    expect(hibAsOwner(fn () => DB::scalar('SELECT reply FROM cases.help_requests WHERE id = ?', [$this->open])))->toBe('Synthetic: withdrawn first.');
});
