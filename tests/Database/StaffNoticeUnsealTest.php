<?php

use App\Actions\Messaging\ListStaffNotices;
use App\Domain\Messaging\StaffNoticeKind;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| Unseal requests waiting in the staff notification centre (issue #210;
| notifications.md §6; domain-model.md §4.2; Q73). Synthetic staff and
| cases only; no vault entry is needed to list a request.
*/

const SNU_OFFICE = '00000000-0000-7000-8000-000000000dd1';

function snuStaff(string $name, string ...$roles): string
{
    $id = test()->staff($name);
    foreach ($roles as $role) {
        DB::insert(
            "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, 'office', ?, ?, ?)",
            [$id, $role, SNU_OFFICE, test()->granter, test()->approver],
        );
    }
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, SNU_OFFICE]);

    return $id;
}

function snuRequest(string $case, string $requester, string $status = 'pending', int $daysAgo = 0): string
{
    return (string) DB::scalar(
        "INSERT INTO identity.unseal_requests (case_id, requested_by, reason_code, reason, legal_basis, status, approved_at, used_at, created_at)
         VALUES (?, ?, 'court_order', 'Synthetic: a court asks for the filer.', 'Synthetic order 1/2019', ?,
                 CASE WHEN ? IN ('approved', 'used', 'expired') THEN now() END, CASE WHEN ? = 'used' THEN now() END,
                 now() - make_interval(days => ?))
         RETURNING id",
        [$case, $requester, $status, $status, $status, $daysAgo],
    );
}

function snuDecide(string $request, string $staffId, string $role, string $decision = 'approved'): void
{
    DB::insert(
        "WITH g AS (INSERT INTO access.step_up_grants (staff_user_id, action, granted_at, expires_at, used_at)
                    VALUES (?, 'identity.unseal', now(), now() + interval '5 minutes', now()) RETURNING id)
         INSERT INTO identity.unseal_approvals (request_id, role, approver_staff_id, decision, step_up_grant_id)
         SELECT ?, ?, ?, ?, g.id FROM g",
        [$staffId, $request, $role, $staffId, $decision],
    );
}

/** @return list<string> "kind reference" of $staffId's items, through the staff role */
function snuItems(string $staffId): array
{
    return test()->asRole('gms_staff', $staffId, fn (): array => array_map(
        fn (object $r): string => "{$r->kind} {$r->reference}",
        DB::select("SELECT kind, reference FROM messaging.staff_notice_items((now() AT TIME ZONE 'Africa/Addis_Ababa')::date) ORDER BY reference, kind"),
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Snu');
    $this->approver = $this->staff('Approver Snu');
    $this->case = $this->case('GMS-2019-007001', SNU_OFFICE);
    $this->officer = snuStaff('Officer Snu', 'case_officer');
    $this->supervisor = snuStaff('Supervisor Snu', 'supervisor');
    $this->dpo = snuStaff('Dpo Snu', 'dpo');
});

it('lists a pending unseal request for the supervisors and the DPO, not the requester', function () {
    $requester = snuStaff('Requesting Supervisor Snu', 'supervisor');
    snuRequest($this->case, $requester);

    expect(snuItems($this->supervisor))->toBe(['approval_waiting GMS-2019-007001'])
        ->and(snuItems($this->dpo))->toBe(['approval_waiting GMS-2019-007001'])
        ->and(snuItems($requester))->toBe([])
        ->and(snuItems($this->officer))->toBe([]);
});

it('stops listing it for a role once that role has decided, and for whoever decided', function () {
    $other = snuStaff('Other Supervisor Snu', 'supervisor');
    $both = snuStaff('Supervisor And Dpo Snu', 'supervisor', 'dpo');
    $request = snuRequest($this->case, $this->officer);

    snuDecide($request, $this->supervisor, 'supervisor');
    expect(snuItems($this->supervisor))->toBe([])
        ->and(snuItems($other))->toBe([])
        ->and(snuItems($both))->toBe(['approval_waiting GMS-2019-007001'])
        ->and(snuItems($this->dpo))->toBe(['approval_waiting GMS-2019-007001']);

    snuDecide($request, $both, 'dpo');
    expect(snuItems($both))->toBe([])
        ->and(snuItems($this->dpo))->toBe([]);
});

it('stops listing it for one who holds both roles once they decided in one of them', function () {
    $both = snuStaff('Supervisor And Dpo Snu', 'supervisor', 'dpo');
    $request = snuRequest($this->case, $this->officer);

    snuDecide($request, $both, 'supervisor');
    expect(snuItems($both))->toBe([])
        ->and(snuItems($this->dpo))->toBe(['approval_waiting GMS-2019-007001']);
});

it('still lists it for those who decided another request', function () {
    $other = $this->case('GMS-2019-007002', SNU_OFFICE);
    snuDecide(snuRequest($other, $this->officer), $this->dpo, 'dpo', 'rejected');
    DB::update("UPDATE identity.unseal_requests SET status = 'rejected' WHERE case_id = ?", [$other]);
    snuRequest($this->case, $this->officer);

    expect(snuItems($this->dpo))->toBe(['approval_waiting GMS-2019-007001']);
});

it('lists only pending requests, however old', function (string $status, array $expected) {
    snuRequest($this->case, $this->officer, $status, 40);

    expect(snuItems($this->dpo))->toBe($expected);
})->with([
    'pending' => ['pending', ['approval_waiting GMS-2019-007001']],
    'approved' => ['approved', []],
    'rejected' => ['rejected', []],
    'used' => ['used', []],
    'expired' => ['expired', []],
]);

it('leaves out a person who cannot see the case, is excluded, disabled or whose role ended', function () {
    snuRequest($this->case, $this->officer);
    $elsewhere = test()->staff('Elsewhere Dpo Snu');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'dpo', 'office', ?, ?, ?)",
        [$elsewhere, '00000000-0000-7000-8000-000000000dd2', $this->granter, $this->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$elsewhere, '00000000-0000-7000-8000-000000000dd2']);
    $excluded = snuStaff('Excluded Dpo Snu', 'dpo');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded]);
    $disabled = snuStaff('Disabled Dpo Snu', 'dpo');
    DB::update("UPDATE access.staff_users SET status = 'disabled', disabled_at = now() WHERE id = ?", [$disabled]);
    $former = snuStaff('Former Dpo Snu');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from, valid_to)
         VALUES (?, 'dpo', 'office', ?, ?, ?, now() - interval '2 days', now() - interval '1 day')",
        [$former, SNU_OFFICE, $this->granter, $this->approver],
    );

    expect(snuItems($elsewhere))->toBe([])
        ->and(snuItems($excluded))->toBe([])
        ->and(snuItems($disabled))->toBe([])
        ->and(snuItems($former))->toBe([])
        ->and(snuItems($this->dpo))->toBe(['approval_waiting GMS-2019-007001']);
});

it('shows it in the centre as an approval waiting, with the case and the time of the request only', function () {
    $request = snuRequest($this->case, $this->officer, daysAgo: 3);
    $list = (new ListStaffNotices)->handle(StaffUser::query()->findOrFail($this->dpo));

    expect($list['items'])->toHaveCount(1)
        ->and($list['items'][0])->toMatchArray([
            'kind' => StaffNoticeKind::ApprovalWaiting,
            'case_id' => $this->case,
            'reference' => 'GMS-2019-007001',
            'level' => null,
            'unread' => true,
        ])
        ->and($list['items'][0]['at'])->toBe((string) DB::scalar('SELECT created_at::text FROM identity.unseal_requests WHERE id = ?', [$request]));
});

it('leaves it out of the daily staff alert of a DPO who cannot see the case or is excluded', function () {
    snuRequest($this->case, $this->officer, daysAgo: 1);
    $elsewhere = test()->staff('Elsewhere Dpo Snu');
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'dpo', 'office', ?, ?, ?)",
        [$elsewhere, '00000000-0000-7000-8000-000000000dd2', $this->granter, $this->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$elsewhere, '00000000-0000-7000-8000-000000000dd2']);
    $excluded = snuStaff('Excluded Dpo Snu', 'dpo');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $excluded]);
    foreach ([$elsewhere, $excluded, $this->dpo] as $id) {
        DB::insert("INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale) VALUES (?, 'email', 'daily', 'am')", [$id]);
    }

    DB::scalar("SELECT messaging.queue_staff_alerts_at(((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + 1 + time '07:30') AT TIME ZONE 'Africa/Addis_Ababa')");

    $counts = fn (string $id): array => array_map(fn (object $r): string => "{$r->status} {$r->case_count}",
        DB::select('SELECT status, case_count FROM messaging.staff_alerts WHERE staff_user_id = ?', [$id]));
    expect($counts($elsewhere))->toBe(['empty 0'])
        ->and($counts($excluded))->toBe(['empty 0'])
        ->and($counts($this->dpo))->toBe(['queued 1']);
});

it('counts it in the DPO\'s daily staff alert', function () {
    snuRequest($this->case, $this->officer, daysAgo: 1);
    DB::insert("INSERT INTO access.staff_alert_choices (staff_user_id, channel, cadence, locale) VALUES (?, 'email', 'daily', 'am')", [$this->dpo]);
    DB::insert('INSERT INTO access.staff_notice_reads (staff_user_id, seen_until) VALUES (?, now())', [$this->dpo]);

    DB::scalar("SELECT messaging.queue_staff_alerts_at(((now() AT TIME ZONE 'Africa/Addis_Ababa')::date + 1 + time '07:30') AT TIME ZONE 'Africa/Addis_Ababa')");

    expect(DB::select('SELECT status, case_count FROM messaging.staff_alerts WHERE staff_user_id = ?', [$this->dpo]))
        ->toEqual([(object) ['status' => 'queued', 'case_count' => 1]]);
});
