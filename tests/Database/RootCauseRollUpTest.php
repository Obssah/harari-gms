<?php

use App\Actions\Cases\RootCauseRollUp;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| The roll-up by root cause (screen C16; issue #1210), read as gms_staff so
| RLS and the exclusion set apply. Synthetic staff, offices, cases and root
| causes only.
*/

/** A staff member with one role, scoped to $office or to the region (null). */
function rcuStaff(string $name, string $role, ?string $office): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/** Tags the case with $code, $minutesAgo minutes ago. */
function rcuTag(string $caseId, string $code, StaffUser $by, int $minutesAgo = 0): void
{
    DB::insert(
        "INSERT INTO cases.root_cause_tags (case_id, code, tagged_by, tagged_role, tagged_at) VALUES (?, ?, ?, 'case_officer', now() - make_interval(mins => ?))",
        [$caseId, $code, $by->id, $minutesAgo],
    );
}

/** @return list<string> "label: cases, offices, without office" per root cause */
function rcuRollUp(StaffUser $user): array
{
    return test()->asRole('gms_staff', null, fn (): array => array_map(
        fn (array $r): string => "{$r['label']}: {$r['cases']}, ".implode(' + ', $r['offices']).", {$r['without_office']}",
        app(RootCauseRollUp::class)->handle($user),
    ));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Rcu');
    $this->approver = $this->staff('Approver Rcu');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RCU-A', 'Synthetic Office Rcu A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-RCU-B', 'Synthetic Office Rcu B') RETURNING id");
    $this->officer = rcuStaff('Officer Rcu', 'case_officer', $this->officeA);
    $this->regional = rcuStaff('Regional Rcu', 'supervisor', null);
    DB::insert("INSERT INTO config.root_causes (code, kind, label) VALUES ('rcu_late', 'service', 'Synthetic: late'), ('rcu_rule', 'regulation', 'Synthetic: rule'), ('rcu_none', 'other', 'Synthetic: never used')");

    $a1 = $this->case('GMS-2019-121001', $this->officeA);
    $a2 = $this->case('GMS-2019-121002', $this->officeA);
    $b1 = $this->case('GMS-2019-121003', $this->officeB);
    $none = $this->case('GMS-2019-121004', null);
    rcuTag($a1, 'rcu_late', $this->officer);
    rcuTag($a2, 'rcu_late', $this->officer, 60);
    rcuTag($a2, 'rcu_rule', $this->officer);
    rcuTag($b1, 'rcu_late', $this->officer);
    rcuTag($none, 'rcu_late', $this->officer);
});

it('counts each case once, under its newest tag, with its lead offices, the most cases first', function () {
    expect(rcuRollUp($this->regional))->toBe([
        'Synthetic: late: 3, Synthetic Office Rcu A + Synthetic Office Rcu B, 1',
        'Synthetic: rule: 1, Synthetic Office Rcu A, 0',
    ]);
});

it('counts only the cases the person may see', function () {
    expect(rcuRollUp($this->officer))->toBe([
        'Synthetic: late: 1, Synthetic Office Rcu A, 0',
        'Synthetic: rule: 1, Synthetic Office Rcu A, 0',
    ]);
});
