<?php

use App\Actions\Cases\ListHolds;
use App\Domain\Cases\CaseNotFound;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page: the case's holds, newest first, and renewing the
| hold of a case on hold (issue #524), over cases.holds (#154) and
| RenewHold (#180). Fixtures by the test superuser; the site itself as
| gms_staff, so RLS and the rules apply. Synthetic staff, offices, cases
| and messages only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function hldStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-hld';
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

/** A case in $state in $office, accepted by $officer. */
function hldCase(string $reference, string $office, StaffUser $officer, string $state): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::update('UPDATE cases.assignments SET ended_at = clock_timestamp() WHERE case_id = ? AND ended_at IS NULL', [$id]);
    DB::insert(
        'INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())',
        [$id, $office, $officer->id],
    );

    return $id;
}

/** A hold placed $placedDaysAgo days ago with this review date, ended with $outcome or open. */
function hldHold(string $caseId, StaffUser $by, string $reason, string $body, string $reviewOn, int $placedDaysAgo, ?string $outcome): void
{
    $message = (string) DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'supervisor', ?, 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [$by->id, $body, $caseId],
    );
    DB::insert(
        'INSERT INTO cases.holds (case_id, reason_code, message_id, review_on, placed_by, placed_at, ended_at, outcome)
         VALUES (?, ?, ?, ?::date, ?, clock_timestamp() - make_interval(days => ?), CASE WHEN ?::text IS NULL THEN NULL ELSE clock_timestamp() - make_interval(days => ? - 5) END, ?)',
        [$caseId, $reason, $message, $reviewOn, $by->id, $placedDaysAgo, $outcome, $placedDaysAgo, $outcome],
    );
}

/** Runs $read as the test superuser and goes back to gms_staff. */
function hldAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** A day counted from today in Addis Ababa, as Y-m-d. */
function hldDay(int $days): string
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay()->addDays($days)->toDateString();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Hld');
    $this->approver = $this->staff('Approver Hld');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HLD-A', 'Synthetic Office Hld') RETURNING id");
    $this->officer = hldStaff('officer.hld@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = hldStaff('supervisor.hld@gms.invalid', 'supervisor', $this->office);
    $this->handler = hldStaff('handler.hld@gms.invalid', 'independent_queue_handler', $this->office);
    $this->appellate = hldStaff('appellate.hld@gms.invalid', 'appellate_officer', $this->office);

    $this->case = hldCase('GMS-2019-524001', $this->office, $this->officer, 'investigation');

    // On hold in another office, out of the officer's sight.
    $elsewhere = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HLD-B', 'Synthetic Office Hld B') RETURNING id");
    $this->hidden = hldCase('GMS-2019-524003', $elsewhere, hldStaff('officer.b.hld@gms.invalid', 'case_officer', $elsewhere), 'on_hold');

    // On hold since 20 days ago, its review date 5 days past; two holds before it.
    $this->held = hldCase('GMS-2019-524002', $this->office, $this->officer, 'on_hold');
    hldHold($this->held, $this->supervisor, 'statutory_process', 'Synthetic: waiting for the land survey.', hldDay(-50), 60, 'resumed');
    hldHold($this->held, $this->supervisor, 'court_case', 'Synthetic: the matter went to court before.', hldDay(-30), 40, 'case_closed');
    hldHold($this->held, $this->supervisor, 'court_case', 'Synthetic: the matter is before the woreda court.', hldDay(-5), 20, null);
    hldHold($this->hidden, $this->supervisor, 'court_case', 'Synthetic: a matter in another office.', hldDay(3), 2, null);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lists the holds newest first, and offers renewal on a case on hold to a supervisor or the queue handler', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Holds', 'The case has not been put on hold.', 'Hold requests'])
        ->assertActionHidden('renew_hold');
    $placed = hldAsOwner(fn () => MyWorkPage::time((string) DB::scalar('SELECT placed_at FROM cases.holds WHERE case_id = ? AND ended_at IS NULL', [$this->held])));
    Livewire::test(CasePage::class, ['case' => $this->held])
        ->assertDontSee('The case has not been put on hold.')
        ->assertSeeInOrder([
            'Holds', 'Newest first.',
            'A court case', 'On hold now', 'Review on '.hldDay(-5), 'Synthetic: the matter is before the woreda court.', 'Placed by Staff supervisor.hld@gms.invalid, '.$placed,
            'A court case', 'Ended: the case was closed', 'Review on '.hldDay(-30), 'Synthetic: the matter went to court before.',
            'A statutory process', 'Ended: the work resumed', 'Review on '.hldDay(-50), 'Synthetic: waiting for the land survey.',
            'Hold requests',
        ])
        ->assertActionHidden('renew_hold');

    $this->actingAs($this->appellate);
    Livewire::test(CasePage::class, ['case' => $this->held])
        ->assertSeeInOrder(['Holds', 'On hold now', 'Ended: the case was closed', 'Ended: the work resumed'])
        ->assertActionHidden('renew_hold');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->held])->assertActionVisible('renew_hold');
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('renew_hold');

    $this->actingAs($this->handler);
    Livewire::test(CasePage::class, ['case' => $this->held])
        ->assertActionVisible('renew_hold')
        ->assertActionExists('renew_hold', fn ($action) => $action->getModalDescription() === 'The case stays on hold with a later review date, and the citizen reads the note. The new date is after the current one, and at most 30 days from today.');
});

it('renews the hold with a note to the citizen and a later review date, and shows both holds at once', function () {
    $this->actingAs($this->supervisor);

    Livewire::test(CasePage::class, ['case' => $this->held])
        ->mountAction('renew_hold')
        ->assertActionDataSet(['language' => 'en'])
        ->setActionData(['public_note' => 'Synthetic: the court has set a new hearing date.', 'language' => 'am', 'review_on' => hldDay(12)])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder([
            'Holds',
            'A court case', 'On hold now', 'Review on '.hldDay(12),
            'A court case', 'Renewed with a later review date', 'Review on '.hldDay(-5),
            'A court case', 'Ended: the case was closed',
        ])
        ->assertActionVisible('renew_hold');

    expect(hldAsOwner(fn () => [
        DB::scalar('SELECT state FROM cases.cases WHERE id = ?', [$this->held]),
        DB::select(
            "SELECT reason_code, review_on::text AS review_on, placed_by, outcome FROM cases.holds WHERE case_id = ? AND (ended_at IS NULL OR outcome = 'renewed') ORDER BY placed_at",
            [$this->held],
        ),
        DB::select(
            "SELECT body, language, author_role FROM messaging.messages WHERE case_id = ? AND body LIKE 'Synthetic: the court has set%'",
            [$this->held],
        ),
    ]))->toEqual([
        'on_hold',
        [
            (object) ['reason_code' => 'court_case', 'review_on' => hldDay(-5), 'placed_by' => $this->supervisor->id, 'outcome' => 'renewed'],
            (object) ['reason_code' => 'court_case', 'review_on' => hldDay(12), 'placed_by' => $this->supervisor->id, 'outcome' => null],
        ],
        [(object) ['body' => 'Synthetic: the court has set a new hearing date.', 'language' => 'am', 'author_role' => 'supervisor']],
    ]);

    // The next renewal starts after the new review date.
    $try = fn (string $day) => Livewire::test(CasePage::class, ['case' => $this->held])
        ->callAction('renew_hold', data: ['public_note' => 'Synthetic: still waiting.', 'language' => 'en', 'review_on' => $day]);
    $try(hldDay(12))->assertHasActionErrors(['review_on' => 'after_or_equal']);
    $try(hldDay(13))->assertHasNoActionErrors()->assertNotified('Saved');
});

it('asks for the note, a known language, and a review date from tomorrow to 30 days', function () {
    $this->actingAs($this->handler);

    $renew = ['public_note' => 'Synthetic: the survey team comes next week.', 'language' => 'en', 'review_on' => hldDay(30)];
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->held])->callAction('renew_hold', data: [...$renew, ...$data]);

    $try(['public_note' => ''])->assertHasActionErrors(['public_note' => 'required']);
    $try(['public_note' => str_repeat('a', 4001)])->assertHasActionErrors(['public_note' => 'max']);
    $try(['language' => 'fr'])->assertHasActionErrors(['language' => 'in']);
    $try(['review_on' => null])->assertHasActionErrors(['review_on' => 'required']);
    $try(['review_on' => hldDay(0)])->assertHasActionErrors(['review_on' => 'after_or_equal']);
    $try(['review_on' => hldDay(31)])->assertHasActionErrors(['review_on' => 'before_or_equal']);

    expect(hldAsOwner(fn () => DB::scalar('SELECT count(*) FROM cases.holds WHERE case_id = ?', [$this->held])))->toBe(3);

    $try(['review_on' => hldDay(1)])->assertHasNoActionErrors()->assertNotified('Saved');
    expect(hldAsOwner(fn () => DB::select('SELECT review_on::text AS review_on, placed_by FROM cases.holds WHERE case_id = ? AND ended_at IS NULL', [$this->held])))
        ->toEqual([(object) ['review_on' => hldDay(1), 'placed_by' => $this->handler->id]]);
});

it('does not renew once the case has left the hold', function () {
    $this->actingAs($this->supervisor);

    $page = Livewire::test(CasePage::class, ['case' => $this->held])->mountAction('renew_hold');
    hldAsOwner(function () {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$this->held]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    });

    $page->setActionData(['public_note' => 'Synthetic: too late.', 'language' => 'en', 'review_on' => hldDay(10)])
        ->callMountedAction()
        ->assertNotNotified('Saved')
        ->assertActionHidden('renew_hold')
        ->assertSeeInOrder(['Holds', 'A court case', 'Ended: the work resumed', 'Review on '.hldDay(-5)]);

    expect(hldAsOwner(fn () => DB::select('SELECT review_on::text AS review_on, outcome FROM cases.holds WHERE case_id = ? ORDER BY placed_at DESC LIMIT 1', [$this->held])))
        ->toEqual([(object) ['review_on' => hldDay(-5), 'outcome' => 'resumed']]);
});

it('reads no holds of a case the person does not see', function () {
    expect(fn () => app(ListHolds::class)->handle($this->officer, $this->hidden))->toThrow(CaseNotFound::class)
        ->and(fn () => app(ListHolds::class)->handle($this->officer, 'GMS-2019-524003'))->toThrow(CaseNotFound::class)
        ->and(array_column(app(ListHolds::class)->handle($this->officer, $this->held), 'review_on'))->toBe([hldDay(-5), hldDay(-30), hldDay(-50)]);
});
