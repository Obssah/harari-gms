<?php

use App\Actions\Sla\ApproveExtension;
use App\Actions\Sla\ListInterimReplies;
use App\Actions\Sla\SendInterimReply;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Sla\InterimReason;
use App\Filament\Pages\CasePage;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The C05 case page, part u: the interim replies on a case and the
| extensions that approved them, with the actions to send one and to
| approve it (issue #498; sla-escalation.md §3; issues #125, #160).
| Fixtures by the test superuser; the site itself as gms_staff, so RLS and
| the sla.* rules apply. Synthetic staff, offices, cases and texts only.
*/

const CIR_TEXT = 'Synthetic: we are waiting for the land office to reply.';

/** A staff member who can sign in, with one role in force in $office. */
function cirStaff(string $email, string $role, string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-cir';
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

/** The running resolution clock's due day in Addis Ababa, plus $days, on the case or $case. */
function cirDue(int $days = 0, ?string $case = null): string
{
    DB::statement('RESET ROLE');
    try {
        $due = (string) DB::scalar(
            "SELECT to_char(due_at AT TIME ZONE 'Africa/Addis_Ababa', 'YYYY-MM-DD') FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution' AND stopped_at IS NULL",
            [$case ?? test()->case],
        );
    } finally {
        DB::statement('SET ROLE gms_staff');
    }

    return CarbonImmutable::parse($due)->addDays($days)->format('Y-m-d');
}

/** Sends an interim reply as $who, outside the page. */
function cirReply(StaffUser $who, int $days): string
{
    return (new SendInterimReply)->handle($who, test()->case, InterimReason::FieldVisitNeeded, CIR_TEXT, 'am', CarbonImmutable::parse(cirDue($days)));
}

/** @return list<array<string, mixed>> the extensions on the case as stored, in order */
function cirExtensions(): array
{
    DB::statement('RESET ROLE');
    try {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            'SELECT e.seq, e.days, e.approved_by::text AS approved_by, e.approver_level, e.step_up_grant_id IS NOT NULL AS stepped
             FROM sla.extensions e JOIN sla.interim_replies r ON r.id = e.interim_reply_id WHERE r.case_id = ? ORDER BY e.seq',
            [test()->case],
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Cir');
    $this->approver = $this->staff('Approver Cir');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CIR-A', 'Synthetic Office Cir') RETURNING id");
    $this->officer = cirStaff('officer.cir@gms.invalid', 'case_officer', $this->office);
    $this->supervisor = cirStaff('supervisor.cir@gms.invalid', 'supervisor', $this->office);
    $this->supervisor2 = cirStaff('supervisor2.cir@gms.invalid', 'supervisor', $this->office);
    $this->head = cirStaff('head.cir@gms.invalid', 'office_head', $this->office);
    $this->triage = cirStaff('triage.cir@gms.invalid', 'triage_officer', $this->office);

    $this->case = $this->case('GMS-2019-498001', $this->office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$this->case]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('shows the interim replies, waiting or approved, with the explanation for the citizen', function () {
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['Interim replies and extensions', 'No interim reply has been sent on this case.']);

    $reply = cirReply($this->officer, 5);
    $date = cirDue(5);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['SLA clocks', 'Interim replies and extensions', 'A field visit is needed, new expected date '.$date,
            'Sent by Staff officer.cir@gms.invalid', 'Waiting for approval; the deadline has not moved',
            'Explanation, for the citizen', 'Amharic', CIR_TEXT])
        ->assertDontSee('No interim reply has been sent on this case.');

    (new ApproveExtension)->handle($this->supervisor, $reply);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSeeInOrder(['A field visit is needed, new expected date '.$date, 'Approved as extension 1, 5 days, by Staff supervisor.cir@gms.invalid'])
        ->assertDontSee('Waiting for approval; the deadline has not moved');

    // A reply left waiting when its clock stopped no longer waits, and
    // another kind of clock running does not let anyone send one.
    cirReply($this->officer, 3);
    DB::statement('RESET ROLE');
    DB::update("UPDATE sla.case_clocks SET stopped_at = now(), met_original = true WHERE case_id = ? AND kind = 'resolution'", [$this->case]);
    DB::insert(
        "INSERT INTO sla.case_clocks (case_id, kind, generation, policy_version_id, started_at, original_due_at, due_at)
         SELECT case_id, 'appeal', 1, policy_version_id, now(), now() + interval '20 days', now() + interval '20 days'
         FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution'",
        [$this->case],
    );
    DB::statement('SET ROLE gms_staff');
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('Not approved before the clock stopped; the deadline did not move')
        ->assertDontSee('Waiting for approval; the deadline has not moved')
        ->assertActionHidden('send_interim_reply');
    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('approve_extension');

    // On a new resolution clock, the first extension is again a supervisor's, without a code,
    // and never the sender's.
    DB::statement('RESET ROLE');
    DB::insert(
        "INSERT INTO sla.case_clocks (case_id, kind, generation, policy_version_id, started_at, original_due_at, due_at)
         SELECT case_id, 'resolution', 2, policy_version_id, now(), now() + interval '20 days', now() + interval '20 days'
         FROM sla.case_clocks WHERE case_id = ? AND kind = 'resolution' AND generation = 1",
        [$this->case],
    );
    DB::statement('SET ROLE gms_staff');
    cirReply($this->supervisor, 2);
    foreach ([$this->head, $this->supervisor] as $who) {
        $this->actingAs($who);
        Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('approve_extension');
    }
    $this->actingAs($this->supervisor2);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertSee('Not approved before the clock stopped')
        ->assertSee('Waiting for approval; the deadline has not moved')
        ->mountAction('approve_extension')
        ->assertFormFieldHidden('step_up_code')
        ->callMountedAction()
        ->assertNotified('Saved');
    expect(array_column(cirExtensions(), 'seq'))->toBe([1, 1]);
});

it('sends an interim reply while the resolution clock runs and none waits', function () {
    $this->actingAs($this->triage);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('send_interim_reply');

    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionVisible('send_interim_reply')
        ->assertActionExists('send_interim_reply', fn (Action $action): bool => $action->getModalDescription()
            === 'PUBLIC: the citizen reads the reason, the explanation and the new expected date. The deadline moves only once the extension is approved.');
    $try = fn (array $data) => Livewire::test(CasePage::class, ['case' => $this->case])->callAction('send_interim_reply', data: [
        ...['reason' => 'legal_advice_needed', 'explanation' => CIR_TEXT, 'language' => 'har', 'new_date' => cirDue(4)],
        ...$data,
    ]);

    $try(['reason' => null])->assertHasActionErrors(['reason' => 'required']);
    $try(['reason' => 'too_busy'])->assertHasActionErrors(['reason' => 'in']);
    $try(['explanation' => ''])->assertHasActionErrors(['explanation' => 'required']);
    $try(['explanation' => 'Too short'])->assertHasActionErrors(['explanation' => 'min']);
    $try(['explanation' => str_repeat('a', 2001)])->assertHasActionErrors(['explanation' => 'max']);
    $try(['language' => 'und'])->assertHasActionErrors(['language' => 'in']);
    $try(['language' => null])->assertHasActionErrors(['language' => 'required']);
    $try(['new_date' => ''])->assertHasActionErrors(['new_date' => 'required']);
    $try(['new_date' => now('Africa/Addis_Ababa')->subDay()->format('Y-m-d')])->assertHasActionErrors(['new_date' => 'after_or_equal']);
    $try(['new_date' => cirDue(0)])->assertHasNoActionErrors()->assertNotified('Not changed')->assertActionMounted('send_interim_reply');
    expect(app(ListInterimReplies::class)->handle($this->officer, $this->case))->toBe([]);

    $try([])->assertHasNoActionErrors()->assertNotified('Saved')
        ->assertSeeInOrder(['Interim replies and extensions', 'Legal advice is needed, new expected date '.cirDue(4), 'Waiting for approval', 'Harari', CIR_TEXT])
        ->assertActionHidden('send_interim_reply');
    $sent = app(ListInterimReplies::class)->handle($this->officer, $this->case);
    expect($sent)->toHaveCount(1)
        ->and([$sent[0]['reason_code'], $sent[0]['explanation'], $sent[0]['explanation_language'], $sent[0]['new_due_date'], $sent[0]['sent_by']])
        ->toBe(['legal_advice_needed', CIR_TEXT, 'har', cirDue(4), $this->officer->id]);

    // One waits, so no one sends another until it is approved.
    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('send_interim_reply');
});

it('lets a supervisor approve the first extension, and the office head later ones with a code', function () {
    cirReply($this->officer, 5);
    $first = cirDue(5);

    foreach ([$this->officer, $this->head, $this->triage] as $who) {
        $this->actingAs($who);
        Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('approve_extension');
    }

    $this->actingAs($this->supervisor);
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->assertActionExists('approve_extension', fn (Action $action): bool => $action->getModalDescription()
            === 'The deadline moves to the date in the interim reply; the first deadline stays on record. A supervisor approves the first extension; the office head approves later ones, with a code.')
        ->mountAction('approve_extension')
        ->assertActionDataSet([])
        ->assertFormFieldHidden('step_up_code')
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['SLA clocks', $first.' 23:59', 'Interim replies and extensions'])
        ->assertActionHidden('approve_extension')
        ->assertActionVisible('send_interim_reply');
    expect(cirExtensions())->toBe([['seq' => 1, 'days' => 5, 'approved_by' => $this->supervisor->id, 'approver_level' => 'supervisor', 'stepped' => false]])
        ->and(cirDue())->toBe($first);

    // The second extension: the supervisor sends it, so not theirs to approve; the head's, with a code.
    cirReply($this->supervisor, 3);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('approve_extension');
    $this->actingAs($this->officer);
    Livewire::test(CasePage::class, ['case' => $this->case])->assertActionHidden('approve_extension');

    $this->actingAs($this->head);
    $code = (new Google2FA)->getCurrentOtp((string) $this->head->getAppAuthenticationSecret());
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('approve_extension', data: ['step_up_code' => $code === '000000' ? '111111' : '000000'])
        ->assertNotified('That code is not right. Try the newest code.')
        ->assertActionMounted('approve_extension');
    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('approve_extension', data: ['step_up_code' => ''])
        ->assertHasActionErrors(['step_up_code' => 'required']);
    expect(cirExtensions())->toHaveCount(1);

    Livewire::test(CasePage::class, ['case' => $this->case])
        ->callAction('approve_extension', data: ['step_up_code' => $code])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved')
        ->assertSeeInOrder(['Approved as extension 1, 5 days', 'Approved as extension 2, 3 days, by Staff head.cir@gms.invalid']);
    expect(array_column(cirExtensions(), 'approver_level'))->toBe(['supervisor', 'office_head'])
        ->and(array_column(cirExtensions(), 'stepped'))->toBe([false, true]);
});

it('lists the replies of this case only, and none of a case out of sight', function () {
    DB::statement('RESET ROLE');
    $elsewhere = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-CIR-B', 'Synthetic Office Cir B') RETURNING id");
    $stranger = cirStaff('stranger.cir@gms.invalid', 'case_officer', $elsewhere);
    DB::statement('SET ROLE gms_staff');
    cirReply($this->officer, 2);
    DB::statement('RESET ROLE');
    $other = $this->case('GMS-2019-498002', $this->office);
    DB::statement('SET ROLE gms_staff');
    (new SendInterimReply)->handle($this->officer, $other, InterimReason::HighVolume, CIR_TEXT, 'en', CarbonImmutable::parse(cirDue(1, $other)));

    expect(fn () => app(ListInterimReplies::class)->handle($stranger, $this->case))->toThrow(CaseNotFound::class)
        ->and(fn () => app(ListInterimReplies::class)->handle($stranger, 'not-a-uuid'))->toThrow(CaseNotFound::class)
        ->and(array_column(app(ListInterimReplies::class)->handle($this->supervisor, $this->case), 'reason_code'))->toBe(['field_visit_needed'])
        ->and(array_column(app(ListInterimReplies::class)->handle($this->supervisor, $other), 'reason_code'))->toBe(['high_volume']);
});
