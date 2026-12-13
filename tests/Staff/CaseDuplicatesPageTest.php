<?php

use App\Actions\Cases\MarkDuplicateSuspected;
use App\Filament\Pages\CasePage;
use App\Filament\Pages\MyWorkPage;
use App\Models\StaffUser;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page: suspected duplicates (issue #530), over
| MarkDuplicateSuspected, ClearDuplicateSuspicion and
| ListDuplicateSuspicions (#224, Q80). Fixtures by the test superuser;
| the site itself as gms_staff, so RLS and the rules apply. Synthetic
| staff, offices, cases and texts only.
*/

/** A staff member who can sign in, with one role in force in $office. */
function cdpStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cdp';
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

/** A case in $state in $office. */
function cdpCase(string $reference, string $office, string $state = 'investigation'): string
{
    $id = test()->case($reference, $office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update(
        "UPDATE cases.cases SET state = ?, closure_reason = CASE WHEN ? = 'closed' THEN 'resolved' END, closed_at = CASE WHEN ? = 'closed' THEN now() END WHERE id = ?",
        [$state, $state, $state, $id],
    );
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** Reads as the test superuser, then goes back to gms_staff. */
function cdpAsOwner(Closure $read): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $read();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return list<object{case_id: string, original_case_id: string, reason: string, marked_by: string, marked_role: string, cleared: bool, clear_reason: ?string, cleared_by: ?string}> every suspicion, oldest first */
function cdpSuspicions(): array
{
    return cdpAsOwner(fn () => DB::select(
        'SELECT case_id::text, original_case_id::text, reason, marked_by::text, marked_role, cleared_at IS NOT NULL AS cleared, clear_reason, cleared_by::text
         FROM cases.duplicate_suspicions ORDER BY marked_at, id',
    ));
}

/** Whether the case carries the duplicate_suspected flag. */
function cdpFlagged(string $case): bool
{
    return cdpAsOwner(fn () => DB::scalar("SELECT 'duplicate_suspected' = ANY (flags) FROM cases.cases WHERE id = ?", [$case]));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cdp');
    $this->approver = $this->staff('Approver Cdp');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CDP-A', 'Synthetic Office Cdp') RETURNING id");
    $this->elsewhere = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CDP-B', 'Synthetic Office Cdp B') RETURNING id");
    $this->officer = cdpStaff('officer.cdp@gms.invalid', 'case_officer', $this->office);
    $this->triage = cdpStaff('triage.cdp@gms.invalid', 'triage_officer', $this->office);
    $this->supervisor = cdpStaff('supervisor.cdp@gms.invalid', 'supervisor', $this->office);
    $this->head = cdpStaff('head.cdp@gms.invalid', 'office_head', $this->office);
    $this->appellate = cdpStaff('appellate.cdp@gms.invalid', 'appellate_officer', $this->office);
    $this->far = cdpStaff('far.cdp@gms.invalid', 'supervisor', $this->elsewhere);

    $this->case = cdpCase('GMS-2019-530001', $this->office);
    $this->other = cdpCase('GMS-2019-530002', $this->office, 'resolved');
    $this->third = cdpCase('GMS-2019-530003', $this->office);
    $this->resolved = cdpCase('GMS-2019-530004', $this->office, 'resolved');
    $this->closed = cdpCase('GMS-2019-530005', $this->office, 'closed');
    $this->hidden = cdpCase('GMS-2019-530006', $this->elsewhere);

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('lets triage, the officer and their seniors mark an open case as a suspected duplicate, shown on both cases', function () {
    foreach ([$this->officer, $this->triage, $this->supervisor, $this->head] as $marker) {
        $this->actingAs($marker);
        Livewire::test(CasePage::class, ['case' => $this->case])
            ->assertActionVisible('mark_duplicate')
            ->assertActionHidden('clear_duplicate')
            ->assertSeeInOrder(['Suspected duplicates', 'No case is suspected of duplicating this one.', 'SLA clocks']);
    }
    $this->actingAs($this->appellate);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('mark_duplicate');

    $this->actingAs($this->officer);
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('mark_duplicate', data: [...['other' => 'GMS-2019-530002', 'reason' => 'Synthetic: the same filer text, the same kebele.'], ...$data]);
    $try(['other' => ''])->assertHasActionErrors(['other' => 'required']);
    $try(['other' => str_repeat('G', 21)])->assertHasActionErrors(['other' => 'max']);
    $try(['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => str_repeat('a', 1001)])->assertHasActionErrors(['reason' => 'max']);
    foreach (['GMS-2019-530006', 'GMS-2019-530001', 'GMS-2019-530099'] as $reference) {
        $try(['other' => $reference])
            ->assertNotified(Notification::make()->danger()->title('Not changed')->body('No other case you can see has that reference.'));
    }
    expect(cdpSuspicions())->toBe([])->and(cdpFlagged($this->case))->toBeFalse();

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionExists('mark_duplicate', fn (Action $action): bool => $action->getModalDescription() === 'This case is flagged as perhaps repeating the other, until a supervisor clears the suspicion. Neither case changes otherwise.');
    $page = $try(['reason' => 'Synthetic: one filer, one kebele, one day.'])->assertHasNoActionErrors()->assertNotified('Saved');
    $markedAt = MyWorkPage::time(cdpAsOwner(fn () => (string) DB::scalar('SELECT marked_at FROM cases.duplicate_suspicions')));
    $page->assertSeeInOrder(['This case may be a duplicate of another.', 'Suspected duplicates', $this->other, 'GMS-2019-530002', 'This case may duplicate it', 'Resolved', 'Synthetic: one filer, one kebele, one day.', 'Staff officer.cdp@gms.invalid, '.$markedAt, 'SLA clocks'])
        ->assertDontSee('No case is suspected of duplicating this one.')
        ->assertActionHidden('clear_duplicate');

    expect(cdpSuspicions())->toEqual([(object) [
        'case_id' => $this->case, 'original_case_id' => $this->other, 'reason' => 'Synthetic: one filer, one kebele, one day.',
        'marked_by' => $this->officer->id, 'marked_role' => 'case_officer', 'cleared' => false, 'clear_reason' => null, 'cleared_by' => null,
    ]])->and(cdpFlagged($this->case))->toBeTrue()->and(cdpFlagged($this->other))->toBeFalse();

    Livewire::test(CasePage::class, ['case' => $this->other])
        ->assertSeeInOrder(['Suspected duplicates', CasePage::urlFor($this->case), 'GMS-2019-530001', 'It may duplicate this case', 'Investigation', 'Synthetic: one filer, one kebele, one day.', 'SLA clocks'])
        ->assertDontSee('This case may be a duplicate of another.');

    $try([])->assertNotified('Not changed');
    expect(cdpSuspicions())->toHaveCount(1);
});

it('offers no mark on a resolved or closed case', function () {
    $this->actingAs($this->supervisor);
    foreach ([$this->resolved, $this->closed] as $case) {
        Livewire::test(CasePage::class, ['case' => $case])->assertActionHidden('mark_duplicate');
    }
});

it('does not mark a case that was closed while the form was open', function () {
    $this->actingAs($this->officer);
    $page = Livewire::test(CasePage::class, ['case' => $this->case])->mountAction('mark_duplicate');
    cdpAsOwner(function () {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now() WHERE id = ?", [$this->case]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    });

    $page->setActionData(['other' => 'GMS-2019-530002', 'reason' => 'Synthetic: too late.'])
        ->callMountedAction()
        ->assertNotNotified('Saved');

    expect(cdpSuspicions())->toBe([]);
});

it('lets a supervisor or office head clear a suspicion from either case, with a reason', function () {
    app(MarkDuplicateSuspected::class)->handle($this->officer, $this->case, $this->other, 'Synthetic: the same filer text.');
    app(MarkDuplicateSuspected::class)->handle($this->officer, $this->third, $this->case, 'Synthetic: the same water point.');
    $suspicions = cdpAsOwner(fn () => DB::select('SELECT id::text AS id FROM cases.duplicate_suspicions ORDER BY marked_at, id'));

    foreach ([$this->officer, $this->triage] as $nonClearer) {
        $this->actingAs($nonClearer);
        Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('clear_duplicate');
    }

    $this->actingAs($this->supervisor);
    $component = Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionVisible('clear_duplicate')
        ->assertActionExists('clear_duplicate', fn (Action $action): bool => $action->getModalDescription() === 'The suspicion ends on both cases. It, and why it was cleared, are kept.')
        ->assertSeeInOrder(['Suspected duplicates', 'GMS-2019-530002', 'This case may duplicate it', 'GMS-2019-530003', 'It may duplicate this case', 'SLA clocks']);
    $options = (fn () => $this->clearableDuplicates())->call($component->instance());
    expect($options)->toBe([$suspicions[0]->id => 'GMS-2019-530002', $suspicions[1]->id => 'GMS-2019-530003']);

    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('clear_duplicate', data: [...['suspicion' => $suspicions[1]->id, 'reason' => 'Synthetic: different water points.'], ...$data]);
    $try(['suspicion' => ''])->assertHasActionErrors(['suspicion' => 'required']);
    $try(['suspicion' => '00000000-0000-0000-0000-000000000000'])->assertHasActionErrors(['suspicion' => 'in']);
    $try(['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => str_repeat('a', 1001)])->assertHasActionErrors(['reason' => 'max']);
    expect(array_column(cdpSuspicions(), 'cleared'))->toBe([false, false]);

    $try([])->assertHasNoActionErrors()->assertNotified('Saved')
        ->assertSee('GMS-2019-530002')
        ->assertDontSee('GMS-2019-530003');
    expect(cdpSuspicions()[1])->toEqual((object) [
        'case_id' => $this->third, 'original_case_id' => $this->case, 'reason' => 'Synthetic: the same water point.',
        'marked_by' => $this->officer->id, 'marked_role' => 'case_officer', 'cleared' => true, 'clear_reason' => 'Synthetic: different water points.', 'cleared_by' => $this->supervisor->id,
    ])->and(cdpFlagged($this->third))->toBeFalse()->and(cdpFlagged($this->case))->toBeTrue();

    $this->actingAs($this->head);
    Livewire::test(CasePage::class, ['case' => $this->other])
        ->callAction('clear_duplicate', data: ['suspicion' => $suspicions[0]->id, 'reason' => 'Synthetic: two filers after all.'])
        ->assertHasNoActionErrors()->assertNotified('Saved')
        ->assertSee('No case is suspected of duplicating this one.')
        ->assertActionHidden('clear_duplicate');
    expect(cdpSuspicions()[0]->clear_reason)->toBe('Synthetic: two filers after all.')
        ->and(cdpFlagged($this->case))->toBeFalse();
});

it('leaves out a suspicion naming a case the person cannot see', function () {
    cdpAsOwner(fn () => DB::insert(
        "INSERT INTO cases.duplicate_suspicions (case_id, original_case_id, reason, marked_by, marked_role) VALUES (?, ?, 'Synthetic: across offices.', ?, 'supervisor')",
        [$this->case, $this->hidden, $this->far->id],
    ));

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('No case is suspected of duplicating this one.')
        ->assertDontSee('GMS-2019-530006')
        ->assertActionHidden('clear_duplicate');
});
