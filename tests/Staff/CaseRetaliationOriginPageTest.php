<?php

use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page: the earlier case a retaliation follow-up follows
| (issue #532), over ShowRetaliationOrigin (#327, A24, Q124). Fixtures
| by the test superuser; the site itself as gms_staff, so RLS and the
| rules apply. Synthetic staff, offices, cases and texts only.
*/

/** A staff member who can sign in, with one role in force in $office, or in the independent queue. */
function rtoStaff(string $email, string $role, ?string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-rto';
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

/** A closed case in $office. */
function rtoClosed(string $reference, ?string $office): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now() WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** A follow-up case, the "yes" to the check-in $afterDays after $original closed on $closedOn. */
function rtoFollowUp(string $reference, string $original, int $afterDays, string $closedOn, string $answeredAt, string $sensitivity = 'senior_official', ?string $office = null): string
{
    $id = test()->case($reference, $office, $sensitivity);
    DB::insert(
        "INSERT INTO cases.retaliation_checkins (case_id, after_days, due_on, chosen_at, asked_at, answered_at, answer, follow_up_case_id)
         VALUES (?, ?, ?::date + ?::int, ?::timestamptz, ?::timestamptz, ?::timestamptz, 'yes', ?)",
        [$original, $afterDays, $closedOn, $afterDays, $closedOn.' 09:00:00+03', $answeredAt, $answeredAt, $id],
    );

    return $id;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rto');
    $this->approver = $this->staff('Approver Rto');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RTO-A', 'Synthetic Office Rto') RETURNING id");
    $this->officer = rtoStaff('officer.rto@gms.invalid', 'case_officer', $this->office);
    $this->queue = rtoStaff('queue.rto@gms.invalid', 'independent_queue_handler', null);

    $this->original = rtoClosed('GMS-2019-532001', $this->office);
    $this->followUp = rtoFollowUp('GMS-2019-532002', $this->original, 90, '2019-01-10', '2019-04-11 10:15:00+03');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'declaration')", [$this->original, $this->queue->id]);
    $this->plain = test()->case('GMS-2019-532003', $this->office);
    $this->noOffice = rtoClosed('GMS-2019-532004', null);
    $this->seen = rtoFollowUp('GMS-2019-532005', $this->noOffice, 30, '2019-02-01', '2019-03-04 08:00:00+03', 'normal', $this->office);
    $this->shown = rtoFollowUp('GMS-2019-532006', rtoClosed('GMS-2019-532007', $this->office), 180, '2019-01-20', '2019-07-20 12:00:00+03', 'normal', $this->office);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('shows the earlier case a follow-up follows, without a link to a case the person cannot open', function () {
    $this->actingAs($this->queue);

    Livewire::test(CasePage::class, ['case' => $this->followUp])
        ->assertSeeInOrder([
            'Where the case is',
            'Retaliation reported', 'The filer answered a check-in after an earlier case closed: they faced retaliation for raising it. This case follows that report.',
            'Earlier case', 'GMS-2019-532001', '(you cannot open it)',
            'Its lead office', 'Synthetic Office Rto',
            'Closed because', 'Resolved',
            'Closed on', '2019-01-10',
            'Check-in', '90 days after it closed',
            'Reported', MyWorkPage::time('2019-04-11 10:15:00+03'),
            'What to see first',
        ])
        ->assertDontSee(CasePage::urlFor($this->original));
});

it('links the earlier case for a person who sees it', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->shown])
        ->assertSeeInOrder(['Retaliation reported', 'Earlier case', CasePage::urlFor((string) DB::scalar("SELECT id FROM cases.cases WHERE reference = 'GMS-2019-532007'")), 'GMS-2019-532007', 'Its lead office', 'Synthetic Office Rto', 'Check-in', '180 days after it closed', 'What to see first'])
        ->assertDontSee('(you cannot open it)');
});

it('says when the earlier case has no lead office', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->seen])
        ->assertSeeInOrder(['Retaliation reported', 'GMS-2019-532004', '(you cannot open it)', 'Its lead office', 'None', 'Closed on', '2019-02-01', 'Check-in', '30 days after it closed', 'What to see first']);
});

it('shows nothing of the kind on any other case', function () {
    $this->actingAs($this->officer);

    Livewire::test(CasePage::class, ['case' => $this->plain])
        ->assertSee('Where the case is')
        ->assertDontSee('Retaliation reported')
        ->assertDontSee('Earlier case');
    Livewire::test(CasePage::class, ['case' => $this->original])
        ->assertDontSee('Retaliation reported');
});
