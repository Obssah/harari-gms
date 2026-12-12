<?php

use App\Actions\Cases\DecideHoldRequest;
use App\Actions\Cases\DecideNoResponseRequest;
use App\Actions\Cases\PutOnHold;
use App\Actions\Cases\RequestHold;
use App\Actions\Cases\RequestNoResponseClosure;
use App\Actions\Messaging\ListStaffNotices;
use App\Domain\Cases\HoldReason;
use App\Domain\Messaging\StaffNoticeKind;
use App\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| The officer is told when their hold or no-response request is decided
| (issue #368; Q144). Synthetic staff, cases and texts only. The cases'
| lead office is A; the supervisor sees the region.
*/

const RDI_OFFICE_A = '00000000-0000-7000-8000-0000000005a1';
const RDI_REASON = 'Synthetic: a court is hearing the same matter.';
const RDI_DECLINE = 'Synthetic: the court case is about another plot of land.';

function rdiStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function rdiCase(string $reference, string $state): string
{
    $id = test()->case($reference, RDI_OFFICE_A);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update('UPDATE cases.cases SET state = ? WHERE id = ?', [$state, $id]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    return $id;
}

/** A case awaiting the citizen whose no-reply period (28 days, no channel) has passed. */
function rdiAwaiting(string $reference): string
{
    $id = rdiCase($reference, 'awaiting_citizen');
    $message = (string) DB::scalar(
        "SELECT messaging.append(c, 'staff', ?::uuid, 'case_officer', 'Synthetic: please send the permit number.', 'en', NULL) FROM cases.cases c WHERE c.id = ?",
        [test()->officer->id, $id],
    );
    DB::insert(
        "INSERT INTO messaging.information_requests (case_id, message_id, requested_by, opened_at) VALUES (?, ?, ?, clock_timestamp() - interval '29 days')",
        [$id, $message, test()->officer->id],
    );

    return $id;
}

function rdiDay(int $days): CarbonImmutable
{
    return CarbonImmutable::now('Africa/Addis_Ababa')->startOfDay()->addDays($days);
}

function rdiAskHold(StaffUser $user, string $caseId): string
{
    return (new RequestHold)->handle($user, $caseId, HoldReason::CourtCase, RDI_REASON, 'en', rdiDay(10));
}

/** @return list<string> $user's request_decided items as references, newest first */
function rdiDecided(StaffUser $user): array
{
    $items = test()->asRole('gms_staff', $user->id, fn () => (new ListStaffNotices)->handle($user)['items']);

    return array_values(array_map(
        fn (array $item): ?string => $item['reference'],
        array_filter($items, fn (array $item): bool => $item['kind'] === StaffNoticeKind::RequestDecided),
    ));
}

function rdiQueue(StaffUser $user): string
{
    DB::insert(
        "INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale) VALUES (?, 'email', 'immediate', 'en') ON CONFLICT (staff_user_id) DO NOTHING",
        [$user->id],
    );
    DB::scalar("SELECT messaging.queue_staff_alerts_at((current_date + time '12:00') AT TIME ZONE 'Africa/Addis_Ababa' + interval '1 day')");
    $row = DB::selectOne('SELECT status, case_count FROM messaging.staff_alerts WHERE staff_user_id = ? ORDER BY queued_at DESC, id DESC LIMIT 1', [$user->id]);

    return $row === null ? 'none' : "{$row->status} {$row->case_count}";
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rdi');
    $this->approver = $this->staff('Approver Rdi');
    $this->officer = rdiStaff('Officer Rdi', 'case_officer', RDI_OFFICE_A);
    $this->colleague = rdiStaff('Colleague Rdi', 'case_officer', RDI_OFFICE_A);
    $this->supervisor = rdiStaff('Supervisor Rdi', 'supervisor');
});

it('tells the officer who asked when a hold request is approved or declined', function () {
    $approved = rdiCase('GMS-2019-001601', 'investigation');
    $declined = rdiCase('GMS-2019-001602', 'investigation');
    $waiting = rdiCase('GMS-2019-001603', 'investigation');
    (new DecideHoldRequest)->approve($this->supervisor, rdiAskHold($this->officer, $approved));
    (new DecideHoldRequest)->decline($this->supervisor, rdiAskHold($this->officer, $declined), RDI_DECLINE);
    rdiAskHold($this->officer, $waiting);

    $items = $this->asRole('gms_staff', $this->officer->id, fn () => (new ListStaffNotices)->handle($this->officer)['items']);
    $decided = array_values(array_filter($items, fn (array $item): bool => $item['kind'] === StaffNoticeKind::RequestDecided));

    expect(array_column($decided, 'reference'))->toEqualCanonicalizing(['GMS-2019-001601', 'GMS-2019-001602'])
        ->and(array_column($decided, 'case_id'))->toEqualCanonicalizing([$approved, $declined])
        ->and($decided[0]['at'])->toBe((string) DB::scalar('SELECT decided_at FROM cases.hold_requests WHERE case_id = ?', [$decided[0]['case_id']]))
        ->and($decided[0]['unread'])->toBeTrue()
        ->and(rdiDecided($this->colleague))->toBe([])
        ->and(rdiDecided($this->supervisor))->toBe([]);
});

it('tells the officer who asked when a no-response request is approved or declined', function () {
    $approved = rdiAwaiting('GMS-2019-001604');
    $declined = rdiAwaiting('GMS-2019-001605');
    (new DecideNoResponseRequest)->approve($this->supervisor, (new RequestNoResponseClosure)->handle($this->officer, $approved));
    (new DecideNoResponseRequest)->decline($this->supervisor, (new RequestNoResponseClosure)->handle($this->officer, $declined), RDI_DECLINE);

    expect(rdiDecided($this->officer))->toEqualCanonicalizing(['GMS-2019-001604', 'GMS-2019-001605'])
        ->and(rdiDecided($this->colleague))->toBe([]);
});

it('says nothing of a lapsed request', function () {
    $held = rdiCase('GMS-2019-001606', 'investigation');
    rdiAskHold($this->officer, $held);
    (new PutOnHold)->handle($this->supervisor, $held, HoldReason::StatutoryProcess, RDI_REASON, 'en', rdiDay(5));
    $answered = rdiAwaiting('GMS-2019-001607');
    (new RequestNoResponseClosure)->handle($this->officer, $answered);
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    DB::update("UPDATE cases.cases SET state = 'investigation' WHERE id = ?", [$answered]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");

    expect(DB::scalar("SELECT count(*) FROM cases.hold_requests WHERE decision = 'lapsed'"))->toBe(1)
        ->and(DB::scalar("SELECT count(*) FROM cases.no_response_requests WHERE decision = 'lapsed'"))->toBe(1)
        ->and(rdiDecided($this->officer))->toBe([]);
});

it('keeps the item for 30 days, and only on a case the officer still sees', function () {
    $old = rdiCase('GMS-2019-001608', 'investigation');
    $recent = rdiCase('GMS-2019-001609', 'investigation');
    $hidden = rdiCase('GMS-2019-001610', 'investigation');
    $oldNr = rdiAwaiting('GMS-2019-001611');
    foreach ([$old, $recent, $hidden] as $case) {
        (new DecideHoldRequest)->decline($this->supervisor, rdiAskHold($this->officer, $case), RDI_DECLINE);
    }
    (new DecideNoResponseRequest)->decline($this->supervisor, (new RequestNoResponseClosure)->handle($this->officer, $oldNr), RDI_DECLINE);

    foreach (['cases.hold_requests' => [$old, $recent], 'cases.no_response_requests' => [$oldNr]] as $table => $cases) {
        $guard = $table === 'cases.hold_requests' ? 'guard_hold_request' : 'guard_no_response_request';
        DB::statement("ALTER TABLE {$table} DISABLE TRIGGER {$guard}");
        foreach ($cases as $case) {
            $age = $case === $recent ? '29 days 23 hours' : '30 days 1 hour';
            // A hold request's review date moves back with it, as its 30 days count from the request.
            $review = $table === 'cases.hold_requests' ? ', review_on = review_on - 31' : '';
            DB::update("UPDATE {$table} SET requested_at = requested_at - ?::interval, decided_at = decided_at - ?::interval{$review} WHERE case_id = ?", [$age, $age, $case]);
        }
        DB::statement("ALTER TABLE {$table} ENABLE TRIGGER {$guard}");
    }
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$hidden, $this->officer->id]);

    expect(rdiDecided($this->officer))->toBe(['GMS-2019-001609']);
});

it('is counted by the staff alerts as a new item, but not on a case the officer no longer sees', function () {
    $case = rdiCase('GMS-2019-001612', 'investigation');
    (new DecideHoldRequest)->decline($this->supervisor, rdiAskHold($this->officer, $case), RDI_DECLINE);
    $hiddenHold = rdiCase('GMS-2019-001613', 'investigation');
    (new DecideHoldRequest)->decline($this->supervisor, rdiAskHold($this->officer, $hiddenHold), RDI_DECLINE);
    $hiddenNr = rdiAwaiting('GMS-2019-001614');
    (new DecideNoResponseRequest)->decline($this->supervisor, (new RequestNoResponseClosure)->handle($this->officer, $hiddenNr), RDI_DECLINE);
    foreach ([$hiddenHold, $hiddenNr] as $hidden) {
        DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$hidden, $this->officer->id]);
    }

    expect(rdiQueue($this->officer))->toBe('queued 1')
        ->and(rdiQueue($this->colleague))->toBe('none');
});

it('matches the database: every kind the notification centre lists', function () {
    $sql = (string) DB::scalar("SELECT pg_get_functiondef('messaging.staff_notice_items(date)'::regprocedure)");
    preg_match_all("/SELECT '([a-z_]+)'/", $sql, $m);

    expect(array_values(array_unique($m[1])))->toEqualCanonicalizing(array_map(fn (StaffNoticeKind $k): string => $k->value, StaffNoticeKind::cases()));
});
