<?php

use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part v: opening the page records case.viewed, and the
| audit trail shows the case's events, newest first, 50 at a time (issue
| #500; C05g; FM-094; Q156). Fixtures by the test superuser; the site
| itself as gms_staff, so RLS and audit.case_trail apply. Synthetic staff,
| offices, cases and events only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cauStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cau';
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

/** $count events on the case, written by the owner, each with details that must not show. */
function cauEvents(int $count, string $kind = 'system', ?string $ref = null, ?string $role = null, string $action = 'sla.synthetic_tick'): void
{
    DB::statement('RESET ROLE');
    try {
        for ($i = 0; $i < $count; $i++) {
            DB::statement(
                "SELECT audit.append(?, ?::uuid, ?, ?, ?::uuid, 'cases.cases:cau', '{\"secret\": \"kept-cau\"}'::jsonb, NULL)",
                [$kind, $ref, $role, $action, test()->case],
            );
        }
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<array<string, mixed>> the case.viewed events on $case, as stored */
function cauViews(string $case): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            "SELECT actor_kind, actor_ref::text AS actor_ref, actor_role, data::text AS data FROM audit.events WHERE case_id = ? AND action = 'case.viewed' ORDER BY id",
            [$case],
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cau');
    $this->approver = $this->staff('Approver Cau');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CAU-A', 'Synthetic Office Cau') RETURNING id");
    $this->otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CAU-B', 'Synthetic Office Cau B') RETURNING id");
    $this->officer = cauStaff('officer.cau@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = cauStaff('supervisor.cau@gms.invalid', 'supervisor', $this->office);

    $this->case = $this->case('GMS-2019-500001', $this->office);
    $this->elsewhere = $this->case('GMS-2019-500002', $this->otherOffice);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('records each opening of the page as case.viewed, under the role the person acts in', function () {
    expect(cauViews($this->case))->toBe([]);

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->call('showOlderAudit');
    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case]);

    // Opening records a view; a request after the page opened does not.
    expect(cauViews($this->case))->toBe([
        ['actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => 'case_officer', 'data' => '{}'],
        ['actor_kind' => 'staff', 'actor_ref' => $this->supervisor->id, 'actor_role' => 'supervisor', 'data' => '{}'],
    ]);
});

it('records no view of a case out of sight', function () {
    StaffSession::start(session()->driver());

    $this->actingAs($this->officer)->get('/cases/'.$this->elsewhere)->assertNotFound();
    expect(cauViews($this->elsewhere))->toBe([]);
});

it('shows who did what and when, newest first, without the details', function () {
    cauEvents(1, 'citizen', action: 'case.rated');
    cauEvents(1, 'staff', $this->supervisor->id, null, 'note.added');
    cauEvents(1);

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['SLA clocks', 'Audit trail', 'When', 'Who', 'What',
            'Staff officer.cau@gms.invalid, as case officer', 'case.viewed',
            'The system', 'sla.synthetic_tick',
            'Staff supervisor.cau@gms.invalid', 'note.added',
            'The citizen', 'case.rated'])
        ->assertDontSee('kept-cau')
        ->assertDontSee('Staff supervisor.cau@gms.invalid, as')
        ->assertDontSee('Show older');
});

it('shows 50 events at first and 50 more each time, across pages of 200', function () {
    cauEvents(259);

    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);
    $trail = fn (): array => $page->instance()->auditTrail();

    // 259 events and the view: 260 in all, the view first.
    expect(count($trail()['events']))->toBe(50)
        ->and($trail()['more'])->toBeTrue()
        ->and($trail()['events'][0]['action'])->toBe('case.viewed')
        ->and($trail()['events'][1]['action'])->toBe('sla.synthetic_tick');
    $page->assertSee('Show older');

    foreach ([100, 150, 200, 250] as $shown) {
        $page->call('showOlderAudit');
        expect(count($trail()['events']))->toBe($shown)->and($trail()['more'])->toBeTrue();
    }
    $page->assertSee('Show older');

    $page->call('showOlderAudit');
    expect(count($trail()['events']))->toBe(260)->and($trail()['more'])->toBeFalse();
    $page->assertDontSee('Show older');
});

it('shows exactly a page with nothing older, and does not let the browser set how many', function () {
    cauEvents(49);

    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case]);
    expect(count($page->instance()->auditTrail()['events']))->toBe(50)
        ->and($page->instance()->auditTrail()['more'])->toBeFalse();
    $page->assertDontSee('Show older');

    expect(fn () => $page->set('auditShown', 100000))->toThrow(Exception::class);
});
