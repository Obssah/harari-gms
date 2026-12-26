<?php

use App\Actions\Identity\Unseal;
use App\Actions\Intake\RegisterCase;
use App\Domain\Identity\UnsealRole;
use App\Domain\Intake\ConfidentialIdentity;
use App\Domain\Intake\Submission;
use App\Filament\Pages\MyWorkPage;
use App\Filament\Pages\UnsealPage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as NotificationFake;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C12 unseal page, part a (issue #544; issue #74; domain-model.md
| §4.2; threat-model.md §6.4; Q170). The unseal requests on the cases the
| person sees; a supervisor and the DPO, neither the requester, approve
| or reject with a step-up; the requester sees the identity once. Fixtures
| by the test superuser; the site itself as gms_staff, so RLS and the
| identity.* rules apply. Synthetic staff, filers and texts only.
*/

const USP_NAME = 'Synthetic Filer Usp-Test';
const USP_FOR = 'Synthetic Represented Usp-Test';
const USP_REASON = 'Synthetic: the regional court asks who filed this complaint.';
const USP_BASIS = 'Synthetic court order 12/2019';

/** A staff member who can sign in, with $roles across the region. */
function uspStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-usp';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by) VALUES (?, ?, 'region', ?, ?)",
            [$user->id, $role, test()->granter, test()->approver],
        );
    }
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, NULL)', [$user->id]);

    return $user->refresh();
}

/** $who's current authenticator code. */
function uspCode(StaffUser $who): string
{
    return (new Google2FA)->getCurrentOtp((string) $who->getAppAuthenticationSecret());
}

/** A confidential case filed by USP_NAME for USP_FOR; returns the case id. */
function uspCase(): string
{
    return app(RegisterCase::class)->handle(
        new Submission(channel: 'web', locale: 'am', description: 'Synthetic complaint about a land office.', descriptionLanguage: 'am'),
        '492107',
        new ConfidentialIdentity(name: USP_NAME, representedPerson: USP_FOR),
    )->caseId;
}

/** Asks for an unseal with the step-up the case page takes first (issue #1169). */
function uspAsk(StaffUser $user, string $caseId, string $reasonCode, string $reason, string $legalBasis): string
{
    test()->stepUp($user->id, UnsealRole::STEP_UP_ACTION, $caseId);

    return app(Unseal::class)->request($user, $caseId, $reasonCode, $reason, $legalBasis);
}

/** $sql as the superuser. */
function uspAsOwner(Closure $call): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $call();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** A time from identity.unseal_requests or identity.unseal_approvals, as the page shows it. */
function uspTime(string $sql, string $id): string
{
    return MyWorkPage::time((string) uspAsOwner(fn () => DB::scalar($sql, [$id])));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Usp');
    $this->approver = $this->staff('Approver Usp');
    $this->officer = uspStaff('officer.usp@gms.invalid', ['case_officer']);
    $this->supervisor = uspStaff('supervisor.usp@gms.invalid', ['supervisor']);
    $this->dpo = uspStaff('dpo.usp@gms.invalid', ['dpo']);
    $this->both = uspStaff('both.usp@gms.invalid', ['supervisor', 'dpo']);
    $this->auditor = uspStaff('auditor.usp@gms.invalid', ['auditor']);
    $this->case = uspCase();
    $this->reference = (string) DB::scalar('SELECT reference FROM cases.cases WHERE id = ?', [$this->case]);
    DB::statement('SET ROLE gms_staff');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('is for everyone who handles cases and the DPO, and not for an auditor', function () {
    $who = fn (StaffUser $user): bool => (function () use ($user): bool {
        $this->actingAs($user);

        return UnsealPage::canAccess();
    })->call($this);

    expect(UnsealPage::canAccess())->toBeFalse()
        ->and([$who($this->officer), $who($this->supervisor), $who($this->dpo), $who($this->auditor)])->toBe([true, true, true, false]);

    StaffSession::start(session()->driver());
    $this->actingAs($this->dpo)->get('/unseal')->assertOk()->assertSee('Unseal requests')->assertSee('No unseal requests on the cases you see');
});

it('refuses the page over HTTP to an auditor', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->auditor)->get('/unseal')->assertForbidden();
});

it('labels the reasons, and shows an unknown code as itself', function () {
    expect(array_keys(UnsealPage::reasons()))->toBe(['court_order', 'threat_to_life', 'investigation_needs_identity', 'other']);

    $request = uspAsk($this->officer, $this->case, 'police_letter', USP_REASON, USP_BASIS);
    $this->actingAs($this->officer);
    Livewire::test(UnsealPage::class)->assertSeeInOrder(['police_letter', USP_REASON]);
    expect($request)->not->toBe('');
});

it('takes a request through both approvals to one view of the identity by the person who asked', function () {
    $request = uspAsk($this->officer, $this->case, 'court_order', USP_REASON, USP_BASIS);
    $asked = uspTime('SELECT created_at FROM identity.unseal_requests WHERE id = ?', $request);

    $this->actingAs($this->officer);
    Livewire::test(UnsealPage::class)
        ->assertSeeInOrder([
            'Requests to reveal who filed a confidential case',
            $this->reference, 'You, '.$asked, 'A court or another lawful order requires it', USP_REASON, USP_BASIS,
            'Waiting for a supervisor and the DPO',
        ])
        ->assertDontSee(USP_NAME)
        ->assertTableActionHidden('decide_supervisor', $request)
        ->assertTableActionHidden('decide_dpo', $request)
        ->assertTableActionHidden('reveal', $request);

    $this->actingAs($this->supervisor);
    Livewire::test(UnsealPage::class)
        ->assertSeeInOrder([$this->reference, 'Staff officer.usp@gms.invalid, '.$asked])
        ->assertTableActionVisible('decide_supervisor', $request)
        ->assertTableActionHidden('decide_dpo', $request)
        ->assertTableActionHidden('reveal', $request)
        ->assertTableActionExists('decide_supervisor', fn (Action $a): bool => $a->getModalDescription() === 'A supervisor and the DPO, neither the person who asked, both approve before the identity can be shown, once, to the person who asked. Read the reason and the legal basis first. One rejection ends the request.', $request);

    $try = fn (array $data) => Livewire::test(UnsealPage::class)->callTableAction('decide_supervisor', $request, $data);
    $try(['decision' => '', 'step_up_code' => ''])->assertHasTableActionErrors(['decision' => 'required', 'step_up_code' => 'required']);
    $try(['decision' => 'maybe', 'step_up_code' => '123456'])->assertHasTableActionErrors(['decision' => 'in']);
    $code = uspCode($this->supervisor);
    $try(['decision' => 'approve', 'step_up_code' => $code === '000000' ? '111111' : '000000'])
        ->assertNotified('That code is not right. Try the newest code.');
    expect(uspAsOwner(fn () => DB::scalar('SELECT count(*) FROM identity.unseal_approvals')))->toBe(0);

    $try(['decision' => 'approve', 'step_up_code' => $code])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Waiting for the DPO', 'Supervisor: approved by you, '.uspTime("SELECT decided_at FROM identity.unseal_approvals WHERE request_id = ? AND role = 'supervisor'", $request)])
        ->assertTableActionHidden('decide_supervisor', $request);

    $this->actingAs($this->both);
    Livewire::test(UnsealPage::class)
        ->assertTableActionHidden('decide_supervisor', $request)
        ->assertTableActionVisible('decide_dpo', $request);

    $this->actingAs($this->dpo);
    Livewire::test(UnsealPage::class)
        ->assertTableActionHidden('decide_supervisor', $request)
        ->callTableAction('decide_dpo', $request, ['decision' => 'approve', 'step_up_code' => uspCode($this->dpo)])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder([
            'Approved: the person who asked may see the identity once, until '.uspTime("SELECT approved_at + interval '24 hours' FROM identity.unseal_requests WHERE id = ?", $request),
            'Supervisor: approved by Staff supervisor.usp@gms.invalid', 'DPO: approved by you',
        ])
        ->assertTableActionHidden('decide_dpo', $request)
        ->assertTableActionHidden('reveal', $request)
        ->assertDontSee(USP_NAME);

    $this->actingAs($this->officer);
    $page = Livewire::test(UnsealPage::class);
    $page->assertTableActionVisible('reveal', $request)
        ->assertTableActionExists('reveal', fn (Action $a): bool => $a->getModalDescription() === 'The identity shows on this page once, to you alone, and is kept nowhere. You cannot see it again. The view is recorded in the audit log.', $request)
        ->assertDontSee(USP_NAME)
        ->callTableAction('reveal', $request)
        ->assertSeeInOrder(['Who filed, shown once', 'Name', USP_NAME, 'Filed for', USP_FOR, 'This is not kept anywhere'])
        ->assertSee('Shown to the person who asked, '.uspTime('SELECT used_at FROM identity.unseal_requests WHERE id = ?', $request))
        ->assertTableActionHidden('reveal', $request);
    // Shown in the page, never in the state Livewire sends back.
    expect(json_encode($page->snapshot, JSON_THROW_ON_ERROR))->not->toContain(USP_NAME)->not->toContain(USP_FOR);
    $page->call('$refresh')
        ->assertDontSee([USP_NAME, USP_FOR, 'Who filed, shown once']);

    expect(uspAsOwner(fn () => DB::scalar('SELECT status FROM identity.unseal_requests WHERE id = ?', [$request])))->toBe('used')
        ->and(uspAsOwner(fn () => DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'identity.unsealed' AND case_id = ?", [$this->case])))->toBe(1);
});

it('ends a request on one rejection, and shows an approval that ran out unused', function () {
    $request = uspAsk($this->officer, $this->case, 'threat_to_life', USP_REASON, USP_BASIS);

    $this->actingAs($this->dpo);
    Livewire::test(UnsealPage::class)
        ->assertSee('Waiting for a supervisor and the DPO')
        ->callTableAction('decide_dpo', $request, ['decision' => 'reject', 'step_up_code' => uspCode($this->dpo)])
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Someone\'s life or safety is at risk', 'Rejected', 'DPO: rejected by you'])
        ->assertTableActionHidden('decide_dpo', $request);

    $this->actingAs($this->supervisor);
    Livewire::test(UnsealPage::class)->assertTableActionHidden('decide_supervisor', $request);

    // Both are made in the test's one transaction; the first is moved back so the order is plain.
    uspAsOwner(fn () => DB::update("UPDATE identity.unseal_requests SET created_at = now() - interval '1 day' WHERE id = ?", [$request]));
    $second = uspAsk($this->officer, $this->case, 'other', USP_REASON, USP_BASIS);
    $this->stepUp($this->supervisor->id, UnsealRole::STEP_UP_ACTION, $this->case);
    app(Unseal::class)->decide($this->supervisor, $second, UnsealRole::Supervisor, true);
    $this->stepUp($this->dpo->id, UnsealRole::STEP_UP_ACTION, $this->case);
    app(Unseal::class)->decide($this->dpo, $second, UnsealRole::Dpo, true);
    uspAsOwner(fn () => DB::update("UPDATE identity.unseal_requests SET approved_at = now() - interval '25 hours' WHERE id = ?", [$second]));

    $this->actingAs($this->officer);
    Livewire::test(UnsealPage::class)
        ->assertSeeInOrder(['Another reason, written in full', 'Expired unused', 'Someone\'s life or safety is at risk', 'Rejected'])
        ->assertTableActionHidden('reveal', $second)
        ->assertDontSee(USP_NAME);
});

it('hides the requests on cases the person cannot see', function () {
    uspAsk($this->officer, $this->case, 'court_order', USP_REASON, USP_BASIS);
    $office = uspAsOwner(fn () => (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-USP', 'Synthetic Office Usp') RETURNING id"));
    $elsewhere = uspAsOwner(function () use ($office): StaffUser {
        $user = new StaffUser(['name' => 'Staff elsewhere.usp', 'email' => 'elsewhere.usp@gms.invalid']);
        $user->password_hash = 'synthetic-password-usp';
        $user->save();
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'supervisor', 'office', ?, ?, ?)",
            [$user->id, $office, $this->granter, $this->approver],
        );
        DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

        return $user->refresh();
    });

    $this->actingAs($elsewhere);
    Livewire::test(UnsealPage::class)
        ->assertSee('No unseal requests on the cases you see')
        ->assertDontSee([$this->reference, USP_REASON]);
});

it('never offers a decision to the person who asked, nor a second one to the person who decided', function () {
    $request = uspAsk($this->supervisor, $this->case, 'court_order', USP_REASON, USP_BASIS);

    $this->actingAs($this->supervisor);
    Livewire::test(UnsealPage::class)
        ->assertSeeInOrder([$this->reference, 'You, '])
        ->assertTableActionHidden('decide_supervisor', $request);

    $this->actingAs($this->both);
    Livewire::test(UnsealPage::class)
        ->assertTableActionVisible('decide_supervisor', $request)
        ->assertTableActionVisible('decide_dpo', $request)
        ->callTableAction('decide_dpo', $request, ['decision' => 'approve', 'step_up_code' => uspCode($this->both)])
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Waiting for a supervisor', 'DPO: approved by you'])
        ->assertTableActionHidden('decide_dpo', $request)
        ->assertTableActionHidden('decide_supervisor', $request);

    $this->actingAs($this->supervisor);
    Livewire::test(UnsealPage::class)->assertTableActionHidden('decide_supervisor', $request);
});

it('keeps the revealed identity out of the session, the log, notifications, queued jobs and every table (threat model §6.4)', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$logged): void {
        $logged[] = $m->message.json_encode($m->context, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
    NotificationFake::fake();
    Mail::fake();
    Queue::fake();

    $request = uspAsk($this->officer, $this->case, 'court_order', USP_REASON, USP_BASIS);
    $this->actingAs($this->supervisor);
    Livewire::test(UnsealPage::class)
        ->callTableAction('decide_supervisor', $request, ['decision' => 'approve', 'step_up_code' => uspCode($this->supervisor)])
        ->assertHasNoTableActionErrors();
    $this->actingAs($this->dpo);
    Livewire::test(UnsealPage::class)
        ->callTableAction('decide_dpo', $request, ['decision' => 'approve', 'step_up_code' => uspCode($this->dpo)])
        ->assertHasNoTableActionErrors();

    $this->actingAs($this->officer);
    Log::info('Synthetic: the log listener hears this.');
    Livewire::test(UnsealPage::class)
        ->callTableAction('reveal', $request)
        ->assertSee([USP_NAME, USP_FOR]);

    // The session, with any flashed Filament notification.
    expect(serialize(session()->all()))->not->toContain(USP_NAME)->not->toContain(USP_FOR);
    // The log: the listener heard the line above, and nothing with the identity.
    expect($logged)->toContain('Synthetic: the log listener hears this.[]')
        ->and(implode("\n", $logged))->not->toContain(USP_NAME)->not->toContain(USP_FOR);
    // Filament's pop-up notifications, kept in the cache until the browser pulls them: the two "Saved", nothing with the identity.
    app(NotificationMailbox::class)->flush();
    $box = new Notifications;
    $box->mount();
    $box->pullNotifications();
    $popUps = json_encode($box->notifications->map(fn (Notification $n): array => $n->toArray())->values()->all(), JSON_THROW_ON_ERROR);
    expect(substr_count($popUps, '"title":"Saved"'))->toBe(2)
        ->and($popUps)->not->toContain(USP_NAME)->not->toContain(USP_FOR);
    // Notifications, mail and queued jobs.
    NotificationFake::assertNothingSent();
    Mail::assertNothingOutgoing();
    expect(serialize(Queue::pushedJobs()))->not->toContain(USP_NAME)->not->toContain(USP_FOR);

    // Every table, read whole as text: the identity is only in the vault, sealed.
    $tables = uspAsOwner(fn () => DB::select(
        "SELECT format('%I.%I', n.nspname, c.relname) AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
         WHERE c.relkind IN ('r', 'p') AND n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname NOT LIKE 'pg\\_%'",
    ));
    $holding = fn (string $text): array => array_values(array_filter(
        array_map(fn (object $t): string => $t->name, $tables),
        fn (string $table): bool => (bool) uspAsOwner(fn () => DB::scalar("SELECT EXISTS (SELECT 1 FROM {$table} t WHERE strpos(t::text, ?) > 0)", [$text])),
    ));
    expect(count($tables))->toBeGreaterThan(50)
        ->and($holding('Synthetic complaint about a land office.'))->not->toBe([])
        ->and($holding(USP_NAME))->toBe([])
        ->and($holding(USP_FOR))->toBe([]);
});
