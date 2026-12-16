<?php

use App\Filament\Pages\UnsealPage;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The DPO's monthly report of unseals on the C12 page (staff-console-map.md
| §8 item 11, part b; issue #590; threat-model.md §6.4; Q180). The DPO
| picks one of the last 24 months; the page lists every request asked
| that month, in Addis Ababa time, with a count of what became of them.
| Requests are written by the test superuser in each state; the page runs
| as gms_staff. Synthetic staff, cases and texts only.
*/

const UMR_REASON = 'Synthetic: the regional court asks who filed this complaint.';
const UMR_BASIS = 'Synthetic court order 12/2019';

/** A staff member who can sign in, with $roles across the region. */
function umrStaff(string $email, array $roles): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-umr';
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

/** A request on a new case $reference, asked at $at, in $status; approved an hour later and used two hours later where the status needs it. */
function umrRequest(string $reference, CarbonImmutable $at, string $status): void
{
    $case = (string) DB::scalar('INSERT INTO cases.cases (reference, lead_office_id) VALUES (?, NULL) RETURNING id', [$reference]);
    DB::insert(
        'INSERT INTO identity.unseal_requests (case_id, requested_by, reason_code, reason, legal_basis, status, created_at, approved_at, used_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $case, test()->officer->id, 'court_order', UMR_REASON, UMR_BASIS, $status, $at->format('Y-m-d H:i:sP'),
            in_array($status, ['approved', 'used', 'expired'], true) ? $at->addHour()->format('Y-m-d H:i:sP') : null,
            $status === 'used' ? $at->addHours(2)->format('Y-m-d H:i:sP') : null,
        ],
    );
}

/** The references the page lists now, sorted. @return list<string> */
function umrListed(Testable $page): array
{
    $references = array_column($page->instance()->getTableRecords()->all(), 'reference');
    sort($references);

    return $references;
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Umr');
    $this->approver = $this->staff('Approver Umr');
    $this->officer = umrStaff('officer.umr@gms.invalid', ['case_officer']);
    $this->supervisor = umrStaff('supervisor.umr@gms.invalid', ['supervisor']);
    $this->dpo = umrStaff('dpo.umr@gms.invalid', ['dpo']);

    // Last month, in Addis Ababa, and this month's first instant there.
    $this->thisMonth = CarbonImmutable::now('Africa/Addis_Ababa')->startOfMonth();
    $this->lastMonth = $this->thisMonth->subMonthNoOverflow();
    umrRequest('HR-2026-UMR01', $this->lastMonth->addDays(2)->setTime(10, 0), 'used');
    umrRequest('HR-2026-UMR02', $this->lastMonth->addDays(5)->setTime(9, 0), 'expired');
    umrRequest('HR-2026-UMR03', $this->lastMonth->addDays(6)->setTime(9, 0), 'rejected');
    umrRequest('HR-2026-UMR04', $this->lastMonth->addDays(10)->setTime(9, 0), 'pending');
    // Half an hour into this month in Addis Ababa: still last month in UTC.
    umrRequest('HR-2026-UMR05', $this->thisMonth->addMinutes(30), 'pending');
    // An hour before last month began.
    umrRequest('HR-2026-UMR06', $this->lastMonth->subHour(), 'rejected');
    DB::statement('SET ROLE gms_staff');

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('offers the last 24 months, newest first, in Addis Ababa time', function () {
    // 22:30 UTC on 31 January is already 1 February in Addis Ababa.
    $months = UnsealPage::months(CarbonImmutable::parse('2026-01-31 22:30:00', 'UTC'));

    expect($months)->toHaveCount(24)
        ->and(array_key_first($months))->toBe('2026-02')
        ->and($months['2026-02'])->toBe('February 2026')
        ->and(array_keys($months)[1])->toBe('2026-01')
        ->and(array_key_last($months))->toBe('2024-03');
});

it('lists every request asked in the chosen month, with what became of them, for the DPO', function () {
    $this->actingAs($this->dpo);
    $page = Livewire::test(UnsealPage::class)->assertActionVisible('month_report')->assertActionHidden('all_requests');
    expect(umrListed($page))->toBe(['HR-2026-UMR01', 'HR-2026-UMR02', 'HR-2026-UMR03', 'HR-2026-UMR04', 'HR-2026-UMR05', 'HR-2026-UMR06']);

    $page->callAction('month_report', data: ['month' => $this->lastMonth->format('Y-m')])->assertHasNoActionErrors()
        ->assertSee('Monthly report, '.$this->lastMonth->format('F Y'))
        ->assertSeeInOrder(['Asked', '4', 'Shown to the person who asked', '1', 'Approved, not yet shown', '0', 'Expired unused', '1', 'Rejected', '1', 'Still waiting', '1'])
        ->assertActionVisible('all_requests');
    expect(umrListed($page))->toBe(['HR-2026-UMR01', 'HR-2026-UMR02', 'HR-2026-UMR03', 'HR-2026-UMR04'])
        ->and($page->instance()->monthCounts())->toBe([
            'Asked' => 4, 'Shown to the person who asked' => 1, 'Approved, not yet shown' => 0,
            'Expired unused' => 1, 'Rejected' => 1, 'Still waiting' => 1,
        ]);

    // The first half hour of this month in Addis Ababa belongs to this month.
    $page->callAction('month_report', data: ['month' => $this->thisMonth->format('Y-m')]);
    expect(umrListed($page))->toBe(['HR-2026-UMR05'])
        ->and($page->instance()->monthCounts()['Still waiting'])->toBe(1);

    $page->callAction('all_requests')->assertDontSee('Monthly report,')->assertActionHidden('all_requests');
    expect(umrListed($page))->toHaveCount(6)
        ->and($page->instance()->monthCounts())->toBe([]);
});

it('counts a request approved and still open as approved, not yet shown', function () {
    DB::statement('RESET ROLE');
    umrRequest('HR-2026-UMR07', CarbonImmutable::now('Africa/Addis_Ababa')->subMinutes(10), 'approved');
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->dpo);

    $page = Livewire::test(UnsealPage::class)->callAction('month_report', data: ['month' => CarbonImmutable::now('Africa/Addis_Ababa')->format('Y-m')]);
    expect($page->instance()->monthCounts()['Approved, not yet shown'])->toBe(1);
});

it('refuses a month that is not offered, and keeps the list whole', function () {
    $this->actingAs($this->dpo);

    $page = Livewire::test(UnsealPage::class)
        ->callAction('month_report', data: ['month' => '2001-01'])->assertHasActionErrors(['month' => 'in']);
    Livewire::test(UnsealPage::class)->callAction('month_report', data: ['month' => null])->assertHasActionErrors(['month' => 'required']);
    expect(umrListed($page))->toHaveCount(6);

    // A month the browser puts into the page's state is refused at the door (issue #1050) ...
    expect(fn () => $page->set('month', '2001-01'))->toThrow(CannotUpdateLockedPropertyException::class);
    expect(umrListed($page))->toHaveCount(6);
    // ... and one not offered is ignored by the page all the same.
    $page->instance()->month = '2001-01';
    expect($page->instance()->reportMonth())->toBeNull();
});

it('gives the report to the DPO alone', function () {
    $this->actingAs($this->supervisor);

    $page = Livewire::test(UnsealPage::class)->assertActionHidden('month_report');
    expect(fn () => $page->set('month', $this->lastMonth->format('Y-m')))->toThrow(CannotUpdateLockedPropertyException::class);
    $page->instance()->month = $this->lastMonth->format('Y-m');
    expect(umrListed($page))->toHaveCount(6)
        ->and($page->instance()->reportMonth())->toBeNull()
        ->and($page->instance()->monthCounts())->toBe([]);
});
