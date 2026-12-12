<?php

use App\Actions\Messaging\ListStaffNotices;
use App\Domain\Messaging\StaffNoticeKind;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| Help from another office in the staff notification centre (FM-042 part
| b; issue #346; Q132, Q133). Synthetic staff, offices and cases only; the
| requests are written straight into the table at chosen times.
*/

/** A member of staff with $role, scoped to the lead office ('office'), the helping office ('helper') or a third office ('third'). */
function hniStaff(string $name, string $role, string $scope = 'office'): StaffUser
{
    $id = test()->staff($name);
    $office = match ($scope) {
        'helper' => test()->helperOffice,
        'third' => test()->thirdOffice,
        default => test()->office,
    };
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, ?, 'office', ?, ?, ?, '2020-01-01 00:00:00+00')",
        [$id, $role, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/**
 * A request on the case to the helping office, asked by the officer $daysAgo days ago,
 * and closed $closedDaysAgo days ago as $status when that is not 'open'.
 */
function hniRequest(string $status = 'open', int $daysAgo = 1, int $closedDaysAgo = 0, ?string $case = null, ?string $to = null): string
{
    $closed = $status !== 'open';

    return (string) DB::scalar(
        "INSERT INTO cases.help_requests (case_id, from_office_id, to_office_id, question, due_on, status, reply,
                                          asked_by, asked_role, asked_at, closed_by, closed_role, closed_at)
         VALUES (?, ?, ?, ?, (now() AT TIME ZONE 'Africa/Addis_Ababa')::date + 5, ?, ?, ?, 'case_officer',
                 now() - make_interval(days => ?), ?, ?, CASE WHEN ? THEN now() - make_interval(days => ?) END)
         RETURNING id",
        [
            $case ?? test()->case, test()->office, $to ?? test()->helperOffice,
            'Does your office hold the 2025 land register for kebele 04?',
            $status, $closed ? 'We do not hold it.' : null, test()->officer->id, $daysAgo,
            $closed ? test()->helperHead->id : null, $closed ? 'office_head' : null, $closed, $closedDaysAgo,
        ],
    );
}

/** @return list<string> $user's items through the staff role, as "kind reference", oldest first */
function hniItems(StaffUser $user): array
{
    return test()->asRole('gms_staff', $user->id, fn (): array => array_map(
        fn (object $r): string => $r->kind.' '.($r->reference ?? '-'),
        DB::select(
            "SELECT kind, reference FROM messaging.staff_notice_items((now() AT TIME ZONE 'Africa/Addis_Ababa')::date) ORDER BY at, kind, reference",
        ),
    ));
}

function hniQueue(StaffUser $user, string $cadence, string $at): string
{
    DB::insert(
        "INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale) VALUES (?, 'email', ?, 'en') ON CONFLICT (staff_user_id) DO NOTHING",
        [$user->id, $cadence],
    );
    DB::scalar("SELECT messaging.queue_staff_alerts_at({$at})");
    $row = DB::selectOne('SELECT status, case_count FROM messaging.staff_alerts WHERE staff_user_id = ? ORDER BY queued_at DESC, id DESC LIMIT 1', [$user->id]);

    return $row === null ? 'none' : "{$row->status} {$row->case_count}";
}

/** Tomorrow at 07:30 in Addis Ababa, as SQL. */
function hniTomorrowMorning(): string
{
    return "((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + 1 + time '07:30') AT TIME ZONE 'Africa/Addis_Ababa'";
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Hni');
    $this->approver = $this->staff('Approver Hni');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HNI-A', 'Synthetic lead office') RETURNING id");
    $this->helperOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HNI-B', 'Synthetic helping office') RETURNING id");
    $this->thirdOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-HNI-C', 'Synthetic third office') RETURNING id");
    $this->officer = hniStaff('Officer Hni', 'case_officer');
    $this->holder = hniStaff('Holder Hni', 'case_officer');
    $this->supervisor = hniStaff('Supervisor Hni', 'supervisor');
    $this->helper = hniStaff('Helper Hni', 'case_officer', 'helper');
    $this->helperHead = hniStaff('Helper Head Hni', 'office_head', 'helper');
    $this->helperAuditor = hniStaff('Helper Auditor Hni', 'auditor', 'helper');
    $this->thirdHead = hniStaff('Third Head Hni', 'office_head', 'third');
    $this->case = $this->case('HR-2026-HNI01', $this->office);
    $this->otherCase = $this->case('HR-2026-HNI02', $this->office);
});

it('tells the staff who handle cases in the office asked of an open request, and nobody else', function () {
    hniRequest();
    hniRequest(case: $this->otherCase, daysAgo: 2);

    expect(hniItems($this->helper))->toBe(['help_waiting -', 'help_waiting -'])
        ->and(hniItems($this->helperHead))->toBe(['help_waiting -', 'help_waiting -'])
        ->and(hniItems($this->helperAuditor))->toBe([])
        ->and(hniItems($this->thirdHead))->toBe([])
        ->and(hniItems($this->officer))->toBe([])
        ->and(hniItems($this->supervisor))->toBe([]);
});

it('keeps a waiting request while it is open, and drops it once answered, declined or withdrawn', function () {
    hniRequest(daysAgo: 45);
    hniRequest('answered', 3, 1, $this->otherCase);
    hniRequest('declined', 3, 1, $this->otherCase, $this->thirdOffice);
    hniRequest('withdrawn', 3, 1);

    expect(hniItems($this->helper))->toBe(['help_waiting -'])
        ->and(hniItems($this->thirdHead))->toBe([]);
});

it('says nothing to a helper excluded from the case, or once the case is tombstoned', function () {
    hniRequest();
    hniRequest(case: $this->otherCase);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->helper->id]);

    expect(hniItems($this->helper))->toBe(['help_waiting -'])
        ->and(hniItems($this->helperHead))->toBe(['help_waiting -', 'help_waiting -']);

    DB::statement('SET LOCAL session_replication_role = replica');
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$this->otherCase]);
    DB::statement('SET LOCAL session_replication_role = origin');

    expect(hniItems($this->helperHead))->toBe(['help_waiting -']);
});

it('tells whoever asked and whoever holds the case now of an answer or a refusal, for 30 days', function () {
    hniRequest('answered', 5, 2);
    hniRequest('declined', 5, 1, $this->otherCase);
    hniRequest('answered', 40, 31, $this->otherCase, $this->thirdOffice);
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at) VALUES (?, ?, ?, clock_timestamp())', [$this->case, $this->office, $this->holder->id]);
    DB::insert('INSERT INTO cases.assignments (case_id, office_id, officer_id, accepted_at, ended_at) VALUES (?, ?, ?, clock_timestamp(), clock_timestamp())', [$this->otherCase, $this->office, $this->holder->id]);

    expect(hniItems($this->officer))->toBe(['help_replied HR-2026-HNI01', 'help_replied HR-2026-HNI02'])
        ->and(hniItems($this->holder))->toBe(['help_replied HR-2026-HNI01'])
        ->and(hniItems($this->supervisor))->toBe([])
        ->and(hniItems($this->helper))->toBe([])
        ->and(hniItems($this->helperHead))->toBe([]);
});

it('says nothing of a withdrawn request, nor to an asker who can no longer see the case, in the centre or an alert', function () {
    hniRequest('withdrawn', 5, 1);
    hniRequest('answered', 5, 1, $this->otherCase);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->otherCase, $this->officer->id]);

    expect(hniItems($this->officer))->toBe([])
        ->and(hniQueue($this->officer, 'immediate', "now() + interval '1 minute'"))->toBe('none');
});

it('shows a waiting request with no case or reference, and a reply with both, at the time each happened', function () {
    $waiting = hniRequest(case: $this->otherCase, daysAgo: 1, to: $this->thirdOffice);
    $replied = hniRequest('answered', 4, 2);
    $head = (new ListStaffNotices)->handle($this->thirdHead);
    $officer = (new ListStaffNotices)->handle($this->officer);

    expect($head['items'])->toHaveCount(1)
        ->and($head['items'][0])->toMatchArray([
            'kind' => StaffNoticeKind::HelpWaiting,
            'case_id' => null,
            'reference' => null,
            'level' => null,
            'unread' => true,
        ])
        ->and($head['items'][0]['at'])->toBe((string) DB::scalar('SELECT asked_at::text FROM cases.help_requests WHERE id = ?', [$waiting]))
        ->and($officer['items'])->toHaveCount(1)
        ->and($officer['items'][0])->toMatchArray([
            'kind' => StaffNoticeKind::HelpReplied,
            'case_id' => $this->case,
            'reference' => 'HR-2026-HNI01',
        ])
        ->and($officer['items'][0]['at'])->toBe((string) DB::scalar('SELECT closed_at::text FROM cases.help_requests WHERE id = ?', [$replied]));
});

it('counts each request waiting in the daily digest even once seen, and a seen reply not at all', function () {
    hniRequest();
    hniRequest(case: $this->otherCase);
    hniRequest('answered', 3, 1, $this->otherCase, $this->thirdOffice);
    DB::insert('INSERT INTO access.staff_notice_reads (staff_user_id, seen_until) VALUES (?, now()), (?, now())', [$this->helper->id, $this->officer->id]);

    expect(hniQueue($this->helper, 'daily', hniTomorrowMorning()))->toBe('queued 2')
        ->and(hniQueue($this->officer, 'daily', hniTomorrowMorning()))->toBe('empty 0');
});

it('alerts at once of a new request or reply, and not again within the hour', function () {
    hniRequest();
    hniRequest('declined', 3, 0, $this->otherCase);
    DB::insert("INSERT INTO access.staff_notice_reads (staff_user_id, seen_until) VALUES (?, now() - interval '2 days'), (?, now() - interval '1 hour')", [$this->helper->id, $this->officer->id]);

    expect(hniQueue($this->helper, 'immediate', "now() + interval '1 minute'"))->toBe('queued 1')
        ->and(hniQueue($this->officer, 'immediate', "now() + interval '1 minute'"))->toBe('queued 1')
        ->and(hniQueue($this->helper, 'immediate', "now() + interval '2 minutes'"))->toBe('queued 1')
        ->and((int) DB::scalar('SELECT count(*) FROM messaging.staff_alerts WHERE staff_user_id = ?', [$this->helper->id]))->toBe(1);
});
