<?php

use App\Actions\Cases\CorrectiveActions;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\CorrectiveActionsPage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C16 corrective actions page, part a: the list, the cases of an
| action, and opening one (issue #516; Q115). Fixtures by the test
| superuser; the site itself as gms_staff, so RLS and the cases.*
| corrective action functions apply. Synthetic staff, offices, cases and
| root causes only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cxaStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cxa';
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

/** The date $days from today in Addis Ababa. */
function cxaDay(int $days): string
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->addDays($days)->toDateString();
}

/** @return list<object> the office's actions as stored, oldest first */
function cxaStored(string $office): array
{
    DB::statement('RESET ROLE');
    try {
        return DB::select('SELECT root_cause_code, title, details, owner_id, due_on::text AS due_on, opened_by FROM cases.corrective_actions WHERE office_id = ? ORDER BY opened_at, id', [$office]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** When the case was linked to an action, as stored. */
function cxaLinkedAt(string $case): string
{
    DB::statement('RESET ROLE');
    try {
        return (string) DB::scalar('SELECT linked_at FROM cases.corrective_action_cases WHERE case_id = ?', [$case]);
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cxa');
    $this->approver = $this->staff('Approver Cxa');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CXA-A', 'Synthetic Office Cxa') RETURNING id");
    $this->other = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CXA-B', 'Synthetic Other Cxa') RETURNING id");
    $this->officer = cxaStaff('officer.cxa@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = cxaStaff('supervisor.cxa@gms.invalid', 'supervisor', $this->office);
    $this->triage = cxaStaff('triage.cxa@gms.invalid', 'triage_officer', $this->office);
    $this->head = cxaStaff('head.cxa@gms.invalid', 'office_head', $this->other);
    $this->regional = cxaStaff('regional.cxa@gms.invalid', 'office_head', $this->other);
    DB::update("UPDATE access.role_assignments SET scope_kind = 'region', scope_id = NULL WHERE staff_user_id = ?", [$this->regional->id]);
    DB::update('UPDATE access.staff_scopes SET office_id = NULL WHERE staff_user_id = ?', [$this->regional->id]);
    DB::insert("INSERT INTO directory.offices (code, name, active) VALUES ('OFF-CXA-C', 'Synthetic Closed Cxa', false)");
    DB::insert("INSERT INTO config.root_causes (code, kind, label, active) VALUES
        ('cxa_late', 'service', 'Synthetic: a late service', true),
        ('cxa_rule', 'regulation', 'Synthetic: an unclear rule', true),
        ('cxa_old', 'law', 'Synthetic: a retired cause', false)");

    $actions = app(CorrectiveActions::class);
    $this->later = $actions->open($this->supervisor, $this->office, 'cxa_late', 'Synthetic: post the hours', 'Synthetic: post the opening hours at the counter.', $this->officer->id, cxaDay(30));
    $this->sooner = $actions->open($this->supervisor, $this->office, 'cxa_rule', 'Synthetic: rewrite the rule', 'Synthetic: rewrite the fee rule in plain words.', $this->supervisor->id, cxaDay(10));
    $this->overdue = $actions->open($this->supervisor, $this->office, 'cxa_late', 'Synthetic: train the desk', 'Synthetic: train the desk staff on the queue.', $this->officer->id, cxaDay(5));
    DB::update('UPDATE cases.corrective_actions SET due_on = ?::date WHERE id = ?', [cxaDay(-3), $this->overdue]);
    $this->done = $actions->open($this->supervisor, $this->office, 'cxa_late', 'Synthetic: fix the sign', 'Synthetic: fix the sign at the gate.', $this->officer->id, cxaDay(20));
    $actions->close($this->supervisor, $this->done, 'done', 'Synthetic: the sign is fixed.');
    $actions->open($this->head, $this->other, 'cxa_late', 'Synthetic: elsewhere', 'Synthetic: an action at another office.', $this->head->id, cxaDay(15));

    $this->first = $this->case('GMS-2019-516001', $this->office);
    $this->second = $this->case('GMS-2019-516002', $this->office);
    foreach ([$this->first, $this->second] as $case) {
        DB::insert("INSERT INTO cases.root_cause_tags (case_id, code, tagged_by, tagged_role) VALUES (?, 'cxa_late', ?, 'case_officer')", [$case, $this->officer->id]);
    }
    DB::insert("INSERT INTO cases.corrective_action_cases (action_id, case_id, linked_by, linked_at) VALUES (?, ?, ?, now() - interval '2 days')", [$this->later, $this->first, $this->supervisor->id]);
    $actions->link($this->officer, $this->later, $this->second);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for case officers, supervisors and office heads', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return CorrectiveActionsPage::canAccess();
    })->call($this);

    expect([$who($this->officer), $who($this->supervisor), $who($this->head), $who($this->triage)])->toBe([true, true, true, false]);

    StaffSession::start(session()->driver());
    $this->actingAs($this->officer)->get('/corrective-actions')->assertOk()->assertSee('Corrective actions')->assertSee('Synthetic: post the hours');
});

it('refuses the page over HTTP to a triage officer', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->triage)->get('/corrective-actions')->assertForbidden();
});

it('lists the actions of the offices the person covers, open ones first, soonest due', function () {
    expect(CorrectiveActionsPage::status('open', true))->toBe('Overdue')
        ->and(CorrectiveActionsPage::status('open', false))->toBe('Open')
        ->and(CorrectiveActionsPage::status('done', false))->toBe('Done')
        ->and(CorrectiveActionsPage::status('dropped', false))->toBe('Dropped')
        ->and(CorrectiveActionsPage::status('done', true))->toBe('Done')
        ->and(CorrectiveActionsPage::status('dropped', true))->toBe('Dropped');

    $this->actingAs($this->officer);
    Livewire::test(CorrectiveActionsPage::class)
        ->assertSeeInOrder([
            'Synthetic: train the desk', 'Synthetic: a late service', 'Synthetic Office Cxa', 'Staff officer.cxa@gms.invalid', cxaDay(-3), 'Overdue', '0',
            'Synthetic: rewrite the rule', 'Synthetic: an unclear rule', 'Staff supervisor.cxa@gms.invalid', cxaDay(10), 'Open', '0',
            'Synthetic: post the hours', 'Staff officer.cxa@gms.invalid', cxaDay(30), 'Open', '2',
            'Synthetic: fix the sign', cxaDay(20), 'Done',
        ])
        ->assertDontSee('Synthetic: elsewhere')
        ->assertActionHidden('open_action');

    $this->actingAs($this->head);
    Livewire::test(CorrectiveActionsPage::class)
        ->assertSee('Synthetic: elsewhere')
        ->assertDontSee('Synthetic: post the hours');
});

it('shows what an action will do and the cases it answers, most recently linked first', function () {
    $this->actingAs($this->officer);
    $content = function (string $action): string {
        $html = '';
        Livewire::test(CorrectiveActionsPage::class)
            ->assertTableActionExists('cases', function (Action $a) use (&$html): bool {
                $view = $a->getModalContent();
                $html = $view instanceof View ? $view->render() : '';

                return $a->getModalHeading() !== '' && $a->getModalSubmitAction() === null;
            }, $action);

        return $html;
    };

    $later = $content($this->later);
    $at = fn (string $text): int|false => strpos($later, $text);
    expect($later)->toContain('Synthetic: post the opening hours at the counter.')
        ->toContain('href="'.CasePage::urlFor($this->second).'"')
        ->toContain('href="'.CasePage::urlFor($this->first).'"')
        ->not->toContain('Outcome')
        ->and($at('Cases it answers'))->toBeLessThan($at('GMS-2019-516002'))
        ->and($at('GMS-2019-516002'))->toBeLessThan($at('Linked by Staff officer.cxa@gms.invalid, '))
        ->and($at('Linked by Staff officer.cxa@gms.invalid, '))->toBeLessThan($at('GMS-2019-516001'))
        ->and($at('GMS-2019-516001'))->toBeLessThan($at('Linked by Staff supervisor.cxa@gms.invalid, '));

    $page = Livewire::test(CorrectiveActionsPage::class)->instance();
    $action = $this->later;
    $links = (fn (): array => $this->cases($action))->call($page);
    expect(array_column($links, 'reference'))->toBe(['GMS-2019-516002', 'GMS-2019-516001'])
        ->and($links[1]['by'])->toBe('Linked by Staff supervisor.cxa@gms.invalid, '.MyWorkPage::time(cxaLinkedAt($this->first)))
        ->and($links[0]['by'])->toBe('Linked by Staff officer.cxa@gms.invalid, '.MyWorkPage::time(cxaLinkedAt($this->second)));

    $done = $content($this->done);
    expect($done)->toContain('Synthetic: fix the sign at the gate.')->toContain('No case is linked yet.')
        ->and(strpos($done, 'Outcome'))->toBeLessThan(strpos($done, 'Synthetic: the sign is fixed.'))
        ->and(strpos($done, 'Synthetic: the sign is fixed.'))->toBeLessThan(strpos($done, 'Cases it answers'));
});

it('opens an action for a manager, with an owner who works for the office', function () {
    $this->actingAs($this->supervisor);
    $page = Livewire::test(CorrectiveActionsPage::class)
        ->assertActionVisible('open_action')
        ->assertActionExists('open_action', fn (Action $a): bool => $a->getModalDescription() === 'For a root cause found in cases, at an office you manage. The office, the root cause and the texts never change once opened; the owner and the due date can.');
    $owners = fn (string $office): array => (fn (): array => $this->owners($office))->call($page->instance());
    expect((fn (): array => $this->offices())->call($page->instance()))->toBe([$this->office => 'Synthetic Office Cxa'])
        ->and($owners($this->other))->toBe([])
        ->and($owners('not-a-uuid'))->toBe([])
        ->and($owners($this->office))
        ->toBe([$this->officer->id => 'Staff officer.cxa@gms.invalid', $this->regional->id => 'Staff regional.cxa@gms.invalid', $this->supervisor->id => 'Staff supervisor.cxa@gms.invalid', $this->triage->id => 'Staff triage.cxa@gms.invalid']);

    $this->actingAs($this->regional);
    $regional = Livewire::test(CorrectiveActionsPage::class)->instance();
    expect((fn (): array => $this->offices())->call($regional))->toBe([$this->office => 'Synthetic Office Cxa', $this->other => 'Synthetic Other Cxa']);

    $this->actingAs($this->supervisor);
    $data = ['office' => $this->office, 'root_cause' => 'cxa_rule', 'title' => '  Synthetic: post the fees  ', 'details' => 'Synthetic: post the fee table at the counter.', 'owner' => $this->officer->id, 'due' => cxaDay(14)];
    $try = fn (array $change) => Livewire::test(CorrectiveActionsPage::class)->callAction('open_action', data: array_merge($data, $change));

    $try(['office' => $this->other, 'root_cause' => 'cxa_old', 'owner' => $this->head->id])
        ->assertHasActionErrors(['office' => 'in', 'root_cause' => 'in', 'owner' => 'in']);
    $try(['title' => 'Shor', 'details' => 'Too short', 'due' => ''])
        ->assertHasActionErrors(['title' => 'min', 'details' => 'min', 'due' => 'required']);
    $try(['office' => '', 'title' => str_repeat('a', 201), 'details' => str_repeat('a', 2001), 'owner' => ''])
        ->assertHasActionErrors(['office' => 'required', 'title' => 'max', 'details' => 'max', 'owner' => 'required']);
    expect(cxaStored($this->office))->toHaveCount(4);

    $try([])->assertHasNoActionErrors()->assertNotified('Saved')->assertSee('Synthetic: post the fees');
    $stored = cxaStored($this->office)[4];
    expect([$stored->root_cause_code, $stored->title, $stored->details, $stored->owner_id, $stored->due_on, $stored->opened_by])
        ->toBe(['cxa_rule', 'Synthetic: post the fees', 'Synthetic: post the fee table at the counter.', $this->officer->id, cxaDay(14), $this->supervisor->id]);
});

it('does not offer opening an action to a case officer, and refuses a past due date', function () {
    $this->actingAs($this->officer);
    Livewire::test(CorrectiveActionsPage::class)->assertActionHidden('open_action');

    $this->actingAs($this->supervisor);
    Livewire::test(CorrectiveActionsPage::class)
        ->callAction('open_action', data: ['office' => $this->office, 'root_cause' => 'cxa_rule', 'title' => 'Synthetic: post the fees', 'details' => 'Synthetic: post the fee table at the counter.', 'owner' => $this->officer->id, 'due' => cxaDay(-1)])
        ->assertHasActionErrors(['due']);
    expect(cxaStored($this->office))->toHaveCount(4);
});

it('rolls the cases up by their current root cause above the actions (screen C16, issue #1210)', function () {
    (function () {
        DB::statement('RESET ROLE');
        // tagged with the rule first, then with the late service: only the newest tag counts
        $retagged = $this->case('GMS-2019-516003', $this->office);
        DB::insert("INSERT INTO cases.root_cause_tags (case_id, code, tagged_by, tagged_role, tagged_at) VALUES (?, 'cxa_rule', ?, 'case_officer', now() - interval '1 day')", [$retagged, $this->officer->id]);
        DB::insert("INSERT INTO cases.root_cause_tags (case_id, code, tagged_by, tagged_role) VALUES (?, 'cxa_late', ?, 'case_officer')", [$retagged, $this->officer->id]);
        // at another office: the officer does not see it
        $elsewhere = $this->case('GMS-2019-516004', $this->other);
        DB::insert("INSERT INTO cases.root_cause_tags (case_id, code, tagged_by, tagged_role) VALUES (?, 'cxa_rule', ?, 'office_head')", [$elsewhere, $this->head->id]);
        DB::statement('SET ROLE gms_staff');
    })->call($this);
    $this->actingAs($this->officer);

    $page = Livewire::test(CorrectiveActionsPage::class);

    expect($page->instance()->rollUp())->toBe([
        [
            'label' => 'Synthetic: a late service', 'cases' => 3, 'offices' => 'Synthetic Office Cxa',
            'action' => 'Synthetic: train the desk', 'more' => 2, 'owner' => 'Staff officer.cxa@gms.invalid', 'status' => 'Overdue', 'color' => 'danger',
        ],
        [
            'label' => 'Synthetic: an unclear rule', 'cases' => 0, 'offices' => '',
            'action' => 'Synthetic: rewrite the rule', 'more' => 0, 'owner' => 'Staff supervisor.cxa@gms.invalid', 'status' => 'Open', 'color' => 'warning',
        ],
    ]);
    $page->assertSeeInOrder(['By root cause', 'Synthetic: a late service', 'Synthetic: train the desk', 'and 2 more', 'Overdue', 'Synthetic: an unclear rule', 'Synthetic: rewrite the rule', 'Open'])
        ->assertDontSee('GMS-2019-516004');

    $this->actingAs($this->head);
    expect(Livewire::test(CorrectiveActionsPage::class)->instance()->rollUp())->toBe([
        [
            'label' => 'Synthetic: an unclear rule', 'cases' => 1, 'offices' => 'Synthetic Other Cxa',
            'action' => null, 'more' => 0, 'owner' => null, 'status' => null, 'color' => 'gray',
        ],
        [
            'label' => 'Synthetic: a late service', 'cases' => 0, 'offices' => '',
            'action' => 'Synthetic: elsewhere', 'more' => 0, 'owner' => 'Staff head.cxa@gms.invalid', 'status' => 'Open', 'color' => 'warning',
        ],
    ]);
});

it('colours an action\'s status: open amber, overdue red, done green, dropped grey (issue #1210)', function () {
    expect([
        CorrectiveActionsPage::statusColor('open', false), CorrectiveActionsPage::statusColor('open', true),
        CorrectiveActionsPage::statusColor('done', false), CorrectiveActionsPage::statusColor('dropped', false),
    ])->toBe(['warning', 'danger', 'success', 'gray']);
});
