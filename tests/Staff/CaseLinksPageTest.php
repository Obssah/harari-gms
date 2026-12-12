<?php

use App\Actions\Cases\LinkCases;
use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part m: linking and unlinking related cases (issue
| #482), over LinkCases and UnlinkCases (#220, Q78). Fixtures by the test
| superuser; the site itself as gms_staff, so RLS and the rules apply.
| Synthetic staff, offices, cases and texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cplStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cpl';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$user->id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user;
}

/** A case in investigation in $office. */
function cplCase(string $reference, string $office): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** Reads as the test superuser, then goes back to gms_staff. */
function cplAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<object{other: string, reason: string, removed: bool, remove_reason: ?string}> the case's links, oldest first */
function cplLinks(): array
{
    return cplAsOwner(fn () => DB::select(
        'SELECT CASE WHEN l.case_id = ? THEN l.linked_case_id ELSE l.case_id END::text AS other, l.reason, l.removed_at IS NOT NULL AS removed, l.remove_reason
         FROM cases.case_links l WHERE ? IN (l.case_id, l.linked_case_id) ORDER BY l.created_at, l.id',
        [test()->case, test()->case],
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cpl');
    $this->approver = $this->staff('Approver Cpl');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CPL-A', 'Synthetic Office Cpl') RETURNING id");
    $this->elsewhere = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CPL-B', 'Synthetic Office Cpl B') RETURNING id");
    $this->officer = cplStaff('officer.cpl@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = cplStaff('supervisor.cpl@gms.invalid', 'supervisor', $this->office);

    $this->case = cplCase('GMS-2019-482001', $this->office);
    $this->other = cplCase('GMS-2019-482002', $this->office);
    $this->third = cplCase('GMS-2019-482003', $this->office);
    cplCase('GMS-2019-482004', $this->elsewhere);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets a supervisor link a related case, shown on both cases', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('link_case')
        ->assertActionHidden('unlink_case');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('link_case')
        ->assertActionHidden('unlink_case');

    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('link_case', data: [...['other' => 'GMS-2019-482002', 'reason' => 'Synthetic: the same road works.'], ...$data]);
    $try(['other' => ''])->assertHasActionErrors(['other' => 'required']);
    $try(['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => str_repeat('a', 1001)])->assertHasActionErrors(['reason' => 'max']);
    foreach (['GMS-2019-482004', 'GMS-2019-482001', 'GMS-2019-482099'] as $reference) {
        $try(['other' => $reference])
            ->assertNotified(Notification::make()->danger()->title('Not changed')->body('No other case you can see has that reference.'));
    }
    expect(cplLinks())->toBe([]);

    $try([])->assertHasNoActionErrors()->assertNotified('Saved')
        ->assertSeeInOrder(['Related cases', 'GMS-2019-482002', 'Related', 'Synthetic: the same road works.', 'Staff supervisor.cpl@gms.invalid', 'SLA clocks'])
        ->assertActionVisible('unlink_case');

    expect(cplLinks())->toEqual([(object) ['other' => $this->other, 'reason' => 'Synthetic: the same road works.', 'removed' => false, 'remove_reason' => null]]);

    Livewire::test(CasePage::class, ['case' => $this->other])
        ->assertSeeInOrder(['Related cases', 'GMS-2019-482001', 'Synthetic: the same road works.', 'SLA clocks']);

    $try([])->assertNotified('Not changed');
});

it('removes one of the links with a reason, and offers no split to remove', function () {
    app(LinkCases::class)->handle($this->supervisor, $this->case, $this->other, 'Synthetic: the same road works.');
    app(LinkCases::class)->handle($this->supervisor, $this->case, $this->third, 'Synthetic: the same contractor.');
    DB::statement('RESET ROLE');
    $split = (string) DB::scalar(
        "INSERT INTO cases.case_links (case_id, linked_case_id, kind, reason, created_by) VALUES (?, ?, 'split_from', 'Synthetic: split off.', ?) RETURNING id",
        [cplCase('GMS-2019-482005', $this->office), $this->case, $this->supervisor->id],
    );
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionHidden('unlink_case');

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('unlink_case')
        ->assertSeeInOrder(['Related cases', 'GMS-2019-482002', 'GMS-2019-482003', 'GMS-2019-482005', 'Split off this case', 'SLA clocks']);
    $links = cplAsOwner(fn () => DB::select("SELECT id::text AS id FROM cases.case_links WHERE kind = 'link' AND linked_case_id = ?", [$this->other]));

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('unlink_case', data: ['link' => $links[0]->id, 'reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('unlink_case', data: ['link' => $split, 'reason' => 'Synthetic: not related after all.'])
        ->assertHasActionErrors(['link' => 'in']);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('unlink_case', data: ['link' => $links[0]->id, 'reason' => 'Synthetic: not related after all.'])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertDontSee('GMS-2019-482002')
        ->assertSee('GMS-2019-482003');

    expect(array_map(fn (object $l): array => [$l->other, $l->removed, $l->remove_reason], cplLinks()))->toEqual([
        [$this->other, true, 'Synthetic: not related after all.'],
        [$this->third, false, null],
        [cplAsOwner(fn () => (string) DB::scalar("SELECT id FROM cases.cases WHERE reference = 'GMS-2019-482005'")), false, null],
    ])->and(cplAsOwner(fn () => DB::scalar('SELECT removed_at IS NULL FROM cases.case_links WHERE id = ?', [$split])))->toBeTrue();
});
