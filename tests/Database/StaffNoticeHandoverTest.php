<?php

use App\Actions\Cases\HandOverCase;
use App\Actions\Messaging\ListStaffNotices;
use App\Domain\Messaging\StaffNoticeKind;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| A case handed to me, in the staff notification centre (issue #234;
| notifications.md §6; Q84, Q85). Synthetic staff and cases only.
*/

function shnStaff(string $name, string $role): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
        [$id, $role, test()->office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, test()->office]);

    return StaffUser::query()->findOrFail($id);
}

/** A case of the office, routed and accepted by $officer (T3, T5). */
function shnCase(string $reference, StaffUser $officer): string
{
    $case = test()->case($reference, test()->office);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'assigned', state_changed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.staff_id', ?, true)", [$officer->id]);
    DB::update("UPDATE cases.cases SET state = 'investigation', state_changed_at = now() WHERE id = ?", [$case]);
    DB::select("SELECT set_config('app.staff_id', '', true)");
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $case;
}

function shnHand(StaffUser $to, ?string $case = null): string
{
    return app(HandOverCase::class)->handle(test()->supervisor, $case ?? test()->case, $to->id, 'The officer is on leave.', null);
}

/** @return list<string> "kind reference" of $user's items through the staff role */
function shnItems(StaffUser $user): array
{
    return test()->asRole('gms_staff', $user->id, fn (): array => array_map(
        fn (object $r): string => $r->kind.' '.($r->reference ?? '-'),
        DB::select("SELECT kind, reference FROM messaging.staff_notice_items((now() AT TIME ZONE 'Africa/Addis_Ababa')::date) ORDER BY at, kind, reference"),
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Shn');
    $this->approver = $this->staff('Approver Shn');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-SHN', 'Synthetic office') RETURNING id");
    $this->officer = shnStaff('Officer Shn', 'case_officer');
    $this->colleague = shnStaff('Colleague Shn', 'case_officer');
    $this->supervisor = shnStaff('Supervisor Shn', 'supervisor');
    $this->case = shnCase('HR-2026-SHN01', $this->officer);
});

it('tells the officer a case was handed to, and nobody else', function () {
    shnHand($this->colleague);

    expect(shnItems($this->colleague))->toBe(['case_handed_over HR-2026-SHN01'])
        ->and(shnItems($this->officer))->toBe([])
        ->and(shnItems($this->supervisor))->toBe([]);
});

it('shows it in the centre as a case handed over, at the moment of the handover, unread', function () {
    $id = shnHand($this->colleague);
    $list = (new ListStaffNotices)->handle($this->colleague);

    expect($list['unread'])->toBe(1)
        ->and($list['items'])->toHaveCount(1)
        ->and($list['items'][0])->toMatchArray([
            'kind' => StaffNoticeKind::CaseHandedOver,
            'case_id' => $this->case,
            'reference' => 'HR-2026-SHN01',
            'level' => null,
            'unread' => true,
        ])
        ->and($list['items'][0]['at'])->toBe((string) DB::scalar('SELECT handed_at::text FROM cases.officer_handovers WHERE id = ?', [$id]));
});

it('keeps it only while the officer still holds the case and sees it', function () {
    $second = shnCase('HR-2026-SHN02', $this->officer);
    shnHand($this->colleague);
    shnHand($this->colleague, $second);
    expect(shnItems($this->colleague))->toBe(['case_handed_over HR-2026-SHN01', 'case_handed_over HR-2026-SHN02']);

    shnHand($this->officer);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$second, $this->colleague->id]);

    expect(shnItems($this->colleague))->toBe([])
        ->and(shnItems($this->officer))->toBe(['case_handed_over HR-2026-SHN01']);
});

it('shows a handover for 30 days', function () {
    $old = $this->case('HR-2026-SHN03', $this->office);
    $from = (string) DB::scalar(
        "INSERT INTO cases.assignments (case_id, office_id, officer_id, assigned_at, accepted_at, ended_at)
         VALUES (?, ?, ?, now() - interval '40 days', now() - interval '40 days', now() - interval '31 days') RETURNING id",
        [$old, $this->office, $this->officer->id],
    );
    $to = (string) DB::scalar(
        "INSERT INTO cases.assignments (case_id, office_id, officer_id, assigned_at, accepted_at)
         VALUES (?, ?, ?, now() - interval '31 days', now() - interval '31 days') RETURNING id",
        [$old, $this->office, $this->colleague->id],
    );
    DB::insert(
        "INSERT INTO cases.officer_handovers (case_id, from_assignment_id, to_assignment_id, reason, handed_by, handed_role, handed_at)
         VALUES (?, ?, ?, 'On leave.', ?, 'supervisor', now() - interval '31 days')",
        [$old, $from, $to, $this->supervisor->id],
    );
    shnHand($this->colleague);

    expect(shnItems($this->colleague))->toBe(['case_handed_over HR-2026-SHN01']);
});

it('sends the new officer an immediate alert for it', function () {
    DB::insert("INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale) VALUES (?, 'email', 'immediate', 'am')", [$this->colleague->id]);
    shnHand($this->colleague);
    DB::scalar("SELECT messaging.queue_staff_alerts_at(now() + interval '1 minute')");

    expect(DB::select('SELECT cadence, case_count, status FROM messaging.staff_alerts WHERE staff_user_id = ?', [$this->colleague->id]))
        ->toEqual([(object) ['cadence' => 'immediate', 'case_count' => 1, 'status' => 'queued']]);
});

it('sends no alert for a case the officer has since been excluded from', function () {
    DB::insert("INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale) VALUES (?, 'email', 'immediate', 'am')", [$this->colleague->id]);
    shnHand($this->colleague);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->colleague->id]);
    DB::scalar("SELECT messaging.queue_staff_alerts_at(now() + interval '1 minute')");

    expect(DB::scalar('SELECT count(*) FROM messaging.staff_alerts WHERE staff_user_id = ?', [$this->colleague->id]))->toBe(0);
});
