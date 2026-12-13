<?php

use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page: help from other offices (FM-042; issue #526), over
| OfficeHelp (#344; Q132). Fixtures by the test superuser; the site itself
| as gms_staff, so RLS and the rules apply. Synthetic staff, offices,
| cases and questions only.
*/

const CXH_QUESTION = 'Does your office hold the 2025 land register for kebele 04?';

/** A staff member who can sign in, with one role in force in $office, or over the independent queue without one. */
function cxhStaff(string $email, string $role, ?string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cxh';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$user->id, $role, $office === null ? 'independent_queue' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** A case in $state with lead office $office, accepted by $officer. */
function cxhCase(string $reference, string $office, StaffUser $officer, string $state, string $sensitivity = 'normal'): string
{
    $id = test()->case($reference, $office, $sensitivity);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        'UPDATE cases.cases SET state = ?, closure_reason = ?, closed_at = ? WHERE id = ?',
        [$state, $state === 'closed' ? 'resolved' : null, $state === 'closed' ? now() : null, $id],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$id, $office, $officer->id],
    );

    return $id;
}

/** A request on $case to $to, asked $askedDaysAgo days ago, due in $dueIn days, and closed $closedDaysAgo days ago as $status unless open. */
function cxhRequest(string $case, string $to, string $status, int $askedDaysAgo, int $dueIn, int $closedDaysAgo = 0, ?string $reply = null): void
{
    $closed = $status !== 'open';
    DB::insert(
        "INSERT INTO cases.help_requests (case_id, from_office_id, to_office_id, question, due_on, status, reply,
                                          asked_by, asked_role, asked_at, closed_by, closed_role, closed_at)
         VALUES (?, ?, ?, ?, (now() AT TIME ZONE 'Africa/Addis_Ababa')::date + ?::int, ?, ?, ?, 'case_officer',
                 now() - make_interval(days => ?), ?, ?, CASE WHEN ? THEN now() - make_interval(days => ?) END)",
        [
            $case, test()->office, $to, 'Synthetic question to '.$status.' office?', $dueIn, $status, $reply,
            test()->officer->id, $askedDaysAgo, $closed ? test()->helper->id : null, $closed ? 'case_officer' : null, $closed, $closedDaysAgo,
        ],
    );
}

/** Runs $read as the test superuser and goes back to gms_staff. */
function cxhAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** A day counted from today in Addis Ababa, as Y-m-d. */
function cxhDay(int $days): string
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay()->addDays($days)->toDateString();
}

/**
 * The offices the page offers to ask, and the requests it offers to withdraw.
 *
 * @return array{0: array<string, string>, 1: array<string, string>}
 */
function cxhOptions(CasePage $page): array
{
    return (fn (): array => [$this->helpOffices(), $this->withdrawableHelpRequests()])->call($page);
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cxh');
    $this->approver = $this->staff('Approver Cxh');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CXH-A', 'Synthetic lead office Cxh') RETURNING id");
    $this->helperOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CXH-B', 'Synthetic helping office Cxh') RETURNING id");
    $this->thirdOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CXH-C', 'Synthetic third office Cxh') RETURNING id");
    $this->closedOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-CXH-D', 'Synthetic closed office Cxh', false) RETURNING id");
    // Last by code, first by name.
    $this->anotherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CXH-E', 'Synthetic another office Cxh') RETURNING id");

    $this->officer = cxhStaff('officer.cxh@gms.invalid', 'case_officer', $this->office);
    $this->colleague = cxhStaff('colleague.cxh@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = cxhStaff('supervisor.cxh@gms.invalid', 'supervisor', $this->office);
    $this->handler = cxhStaff('handler.cxh@gms.invalid', 'independent_queue_handler', $this->office);
    $this->queueHandler = cxhStaff('queue.cxh@gms.invalid', 'independent_queue_handler', null);
    $this->auditor = cxhStaff('appellate.cxh@gms.invalid', 'appellate_officer', $this->office);
    $this->helper = cxhStaff('helper.cxh@gms.invalid', 'case_officer', $this->helperOffice);
    $this->triage = cxhStaff('triage.cxh@gms.invalid', 'triage_officer', $this->office);

    $this->case = cxhCase('GMS-2019-526001', $this->office, $this->officer, 'investigation');
    $this->closed = cxhCase('GMS-2019-526002', $this->office, $this->officer, 'closed');
    $this->senior = cxhCase('GMS-2019-526003', $this->office, $this->officer, 'investigation', 'senior_official');

    // A case with requests in every status.
    $this->history = cxhCase('GMS-2019-526004', $this->office, $this->officer, 'investigation');
    cxhRequest($this->history, $this->helperOffice, 'answered', 9, 2, 3, 'Synthetic: yes, we hold it.');
    cxhRequest($this->history, $this->thirdOffice, 'declined', 8, 2, 1, 'Synthetic: not our records.');
    cxhRequest($this->history, $this->closedOffice, 'withdrawn', 7, 2, 2, 'Synthetic: no longer needed.');
    cxhRequest($this->history, $this->helperOffice, 'open', 6, 4);
    cxhRequest($this->history, $this->thirdOffice, 'open', 5, -1);
    cxhRequest($this->history, $this->anotherOffice, 'declined', 10, 1, 4, 'Synthetic: declined long ago.');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lists the requests, open first by due day, then closed, most recently closed first', function () {
    $this->actingAs($this->auditor);

    $asked = fn (int $days) => cxhAsOwner(fn () => MyWorkPage::time((string) DB::scalar('SELECT asked_at FROM cases.help_requests WHERE case_id = ? AND asked_at < now() - make_interval(days => ?) ORDER BY asked_at DESC LIMIT 1', [$this->history, $days - 1])));
    $closed = fn (string $status) => cxhAsOwner(fn () => MyWorkPage::time((string) DB::scalar('SELECT closed_at FROM cases.help_requests WHERE case_id = ? AND status = ? AND to_office_id <> ?', [$this->history, $status, $this->anotherOffice])));

    Livewire::test(CasePage::class, ['case' => $this->history])
        ->assertDontSee('No other office has been asked for help.')
        ->assertSeeInOrder([
            'Help from other offices', 'The office asked never sees the case.',
            'Synthetic third office Cxh, due '.cxhDay(-1).' · Overdue', 'Synthetic question to open office?', 'Asked by Staff officer.cxh@gms.invalid, '.$asked(5),
            'Synthetic helping office Cxh, due '.cxhDay(4).' · Open', 'Asked by Staff officer.cxh@gms.invalid, '.$asked(6),
            'Synthetic third office Cxh, due '.cxhDay(2).' · Declined', 'Synthetic question to declined office?',
            'Why it was declined', 'Staff helper.cxh@gms.invalid, '.$closed('declined'), 'Synthetic: not our records.',
            'Synthetic closed office Cxh, due '.cxhDay(2).' · Withdrawn', 'Why it was withdrawn', 'Synthetic: no longer needed.',
            'Synthetic helping office Cxh, due '.cxhDay(2).' · Answered', 'Answer', 'Synthetic: yes, we hold it.',
            'Synthetic another office Cxh, due '.cxhDay(1).' · Declined', 'Synthetic: declined long ago.',
            'Internal notes',
        ])
        ->assertActionHidden('withdraw_help_request');

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Help from other offices', 'No other office has been asked for help.', 'Internal notes']);
});

it('offers to ask the other active offices without an open request, while the case is worked on and not senior-official', function () {
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])->assertActionVisible('ask_office_help');
    expect(cxhOptions($page->instance()))->toBe([
        [$this->anotherOffice => 'Synthetic another office Cxh', $this->helperOffice => 'Synthetic helping office Cxh', $this->thirdOffice => 'Synthetic third office Cxh'],
        [],
    ]);

    // Two offices have an open request on this case; the other's was declined.
    $history = Livewire::test(CasePage::class, ['case' => $this->history])->assertActionVisible('ask_office_help');
    expect(cxhOptions($history->instance())[0])->toBe([$this->anotherOffice => 'Synthetic another office Cxh']);
    Livewire::test(CasePage::class, ['case' => $this->closed])->assertActionHidden('ask_office_help');

    // Triage sees the case but does not handle it.
    $this->actingAs($this->triage);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('Help from other offices')
        ->assertActionHidden('ask_office_help')
        ->assertActionHidden('withdraw_help_request');

    $this->actingAs($this->handler);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionVisible('ask_office_help');

    // The independent queue sees the senior-official case, but help is not asked on it.
    $this->actingAs($this->queueHandler);
    Livewire::test(CasePage::class, ['case' => $this->senior])
        ->assertSee('Help from other offices')
        ->assertActionHidden('ask_office_help');
});

it('asks another office, and shows the request at once', function () {
    $this->actingAs($this->officer);

    $page = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionExists('ask_office_help', fn ($action) => $action->getModalDescription() === 'One question to another office, answered by the day it is due. The office asked reads the question, your office and the due day, never the case.')
        ->callAction('ask_office_help', data: ['office' => $this->thirdOffice, 'question' => CXH_QUESTION, 'due' => cxhDay(0)])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Help from other offices', 'Synthetic third office Cxh, due '.cxhDay(0), 'Open', CXH_QUESTION, 'Asked by Staff officer.cxh@gms.invalid,'])
        ->assertActionVisible('withdraw_help_request');

    $request = cxhAsOwner(fn () => (string) DB::scalar('SELECT id FROM cases.help_requests WHERE case_id = ?', [$this->case]));
    expect(cxhOptions($page->instance()))->toBe([
        [$this->anotherOffice => 'Synthetic another office Cxh', $this->helperOffice => 'Synthetic helping office Cxh'],
        [$request => 'Synthetic third office Cxh, due '.cxhDay(0)],
    ])->and(cxhAsOwner(fn () => DB::select(
        'SELECT from_office_id, to_office_id, question, due_on::text AS due_on, status, asked_by, asked_role FROM cases.help_requests WHERE case_id = ?',
        [$this->case],
    )))->toEqual([(object) [
        'from_office_id' => $this->office, 'to_office_id' => $this->thirdOffice, 'question' => CXH_QUESTION, 'due_on' => cxhDay(0),
        'status' => 'open', 'asked_by' => $this->officer->id, 'asked_role' => 'case_officer',
    ]]);
});

it('asks for an offered office, a question of 10 to 2000 characters, and a due day from today', function () {
    $this->actingAs($this->officer);

    $ask = ['office' => $this->helperOffice, 'question' => CXH_QUESTION, 'due' => cxhDay(3)];
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction('ask_office_help', data: [...$ask, ...$data]);

    $try(['office' => null])->assertHasActionErrors(['office' => 'required']);
    $try(['office' => $this->office])->assertHasActionErrors(['office' => 'in']);
    $try(['office' => $this->closedOffice])->assertHasActionErrors(['office' => 'in']);
    $try(['question' => ''])->assertHasActionErrors(['question' => 'required']);
    $try(['question' => 'Too short'])->assertHasActionErrors(['question' => 'min']);
    $try(['question' => str_repeat('a', 2001)])->assertHasActionErrors(['question' => 'max']);
    $try(['due' => null])->assertHasActionErrors(['due' => 'required']);
    $try(['due' => cxhDay(-1)])->assertHasActionErrors(['due' => 'after_or_equal']);

    expect(cxhAsOwner(fn () => DB::scalar('SELECT count(*) FROM cases.help_requests WHERE case_id = ?', [$this->case])))->toBe(0);

    $try(['question' => str_repeat('a', 10)])->assertHasNoActionErrors()->assertNotified('Saved');
});

it('lets whoever asked, a supervisor or the queue handler withdraw an open request, with a reason', function () {
    $requests = cxhAsOwner(fn () => DB::select("SELECT id, to_office_id FROM cases.help_requests WHERE case_id = ? AND status = 'open' ORDER BY due_on", [$this->history]));
    $open = [
        $requests[0]->id => 'Synthetic third office Cxh, due '.cxhDay(-1),
        $requests[1]->id => 'Synthetic helping office Cxh, due '.cxhDay(4),
    ];

    $this->actingAs($this->colleague);
    Livewire::test(CasePage::class, ['case' => $this->history])->assertActionHidden('withdraw_help_request');

    $this->actingAs($this->handler);
    expect(cxhOptions(Livewire::test(CasePage::class, ['case' => $this->history])->assertActionVisible('withdraw_help_request')->instance())[1])->toBe($open);

    $this->actingAs($this->officer);
    expect(cxhOptions(Livewire::test(CasePage::class, ['case' => $this->history])->instance())[1])->toBe($open);

    $this->actingAs($this->supervisor);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->history])
        ->callAction('withdraw_help_request', data: [...['request' => $requests[1]->id, 'reason' => 'Synthetic: found it in our own files.'], ...$data]);

    $try(['request' => null])->assertHasActionErrors(['request' => 'required']);
    $try(['request' => $this->case])->assertHasActionErrors(['request' => 'in']);
    $try(['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => 'No'])->assertHasActionErrors(['reason' => 'min']);
    $try(['reason' => str_repeat('a', 2001)])->assertHasActionErrors(['reason' => 'max']);

    $try([])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder([
            'Synthetic third office Cxh, due '.cxhDay(-1), 'Overdue',
            'Synthetic helping office Cxh, due '.cxhDay(4), 'Withdrawn', 'Why it was withdrawn', 'Staff supervisor.cxh@gms.invalid,', 'Synthetic: found it in our own files.',
            'Synthetic third office Cxh, due '.cxhDay(2), 'Declined',
        ]);

    expect(cxhAsOwner(fn () => DB::select('SELECT status, reply, closed_by, closed_role FROM cases.help_requests WHERE id = ?', [$requests[1]->id])))
        ->toEqual([(object) ['status' => 'withdrawn', 'reply' => 'Synthetic: found it in our own files.', 'closed_by' => $this->supervisor->id, 'closed_role' => 'supervisor']]);
});

it('tells the person when the request was closed first', function () {
    $this->actingAs($this->officer);
    $request = cxhAsOwner(fn () => (string) DB::scalar("SELECT id FROM cases.help_requests WHERE case_id = ? AND status = 'open' ORDER BY due_on DESC LIMIT 1", [$this->history]));

    $page = Livewire::test(CasePage::class, ['case' => $this->history])->mountAction('withdraw_help_request');
    cxhAsOwner(fn () => DB::update("UPDATE cases.help_requests SET status = 'answered', reply = 'Synthetic: answered first.', closed_by = ?, closed_role = 'case_officer', closed_at = now() WHERE id = ?", [$this->helper->id, $request]));

    $page->setActionData(['request' => $request, 'reason' => 'Synthetic: too late.'])
        ->callMountedAction()
        ->assertHasActionErrors(['request' => 'in']);

    expect(cxhAsOwner(fn () => DB::scalar('SELECT status FROM cases.help_requests WHERE id = ?', [$request])))->toBe('answered');
});
