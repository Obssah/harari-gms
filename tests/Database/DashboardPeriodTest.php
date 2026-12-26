<?php

use App\Actions\Analytics\ListRepeatIssueOffices;
use App\Actions\Analytics\RefreshCaseFacts;
use App\Actions\Analytics\ShowDashboardPeriod;
use App\Domain\Analytics\DashboardRefused;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/*
| The executive dashboard over a period, and the repeat-issue offices
| (screen C17; issue #1215; Q91). Synthetic cases only, written straight
| into the tables with the triggers off, so each test sets exactly the
| facts it counts.
*/

function dprStaff(string $name, string $role, string $scopeKind = 'region', ?string $scopeId = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by, valid_from) VALUES (?, ?, ?, ?, ?, ?, '2020-01-01 00:00:00+00')",
        [$id, $role, $scopeKind, $scopeId, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/** $count cases filed on the tenth of $month (Y-m), with these columns; their ids. */
function dprCases(int $count, string $month, array $columns = []): array
{
    static $n = 0;
    $ids = [];
    for ($i = 0; $i < $count; $i++) {
        $n++;
        $row = $columns + [
            'reference' => sprintf('GMS-2026-%06d', 121500 + $n),
            'created_at' => "{$month}-10 09:00:00+03",
            'state' => 'registered',
            'channel' => 'web',
            'lead_office_id' => test()->officeA,
        ];
        DB::statement('SET LOCAL session_replication_role = replica');
        $ids[] = (string) DB::scalar(
            'INSERT INTO cases.cases ('.implode(', ', array_keys($row)).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).') RETURNING id',
            array_values($row),
        );
        DB::statement('SET LOCAL session_replication_role = origin');
    }

    return $ids;
}

/** Tags each case with $code. */
function dprTag(array $caseIds, string $code): void
{
    foreach ($caseIds as $id) {
        DB::insert("INSERT INTO cases.root_cause_tags (case_id, code, tagged_by, tagged_role) VALUES (?, ?, ?, 'case_officer')", [$id, $code, test()->granter]);
    }
}

/** @return array<string, array<string, mixed>> */
function dprPeriod(StaffUser $user, string $from, string $to, string $by = 'region'): array
{
    app(RefreshCaseFacts::class)->handle();

    return test()->asRole('gms_staff', $user->id, fn () => app(ShowDashboardPeriod::class)->handle($user, $from, $to, $by));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Dpr');
    $this->approver = $this->staff('Approver Dpr');
    DB::statement('DELETE FROM directory.offices');
    DB::statement('DELETE FROM directory.woredas');
    $this->officeA = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DPR-A', 'Synthetic office Dpr A') RETURNING id");
    $this->officeB = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DPR-B', 'Synthetic office Dpr B') RETURNING id");
    $this->officeC = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DPR-C', 'Synthetic office Dpr C') RETURNING id");
    $this->viewer = dprStaff('Viewer Dpr', 'president_office_viewer');
    $this->head = dprStaff('Head Dpr', 'office_head', 'office', $this->officeB);
    $this->officer = dprStaff('Officer Dpr', 'case_officer', 'office', $this->officeA);
    DB::insert("INSERT INTO config.root_causes (code, kind, label) VALUES ('dpr_late', 'service', 'Synthetic: late'), ('dpr_rule', 'regulation', 'Synthetic: rule')");
});

it('gives the figures of a period when every month shows them', function () {
    dprCases(6, '2026-01');
    dprCases(7, '2026-02');
    dprCases(5, '2026-03', ['state' => 'closed', 'closed_at' => '2026-03-20 09:00:00+03', 'closure_reason' => 'resolved', 'appeal_count' => 1]);

    $region = dprPeriod($this->viewer, '2026-01-01', '2026-03-31')['region'];

    expect($region['filed'])->toBe(18)
        ->and($region['appeal_rate'])->toBe(0.278)
        ->and($region['still_open'])->toBeNull()   // March has none open: hidden there, so here
        ->and($region['on_time_rate'])->toBeNull()
        ->and($region['mean_rating'])->toBeNull();
});

it('hides a figure of the period when one of its months hides it, so no month is given away', function () {
    dprCases(9, '2026-01');
    dprCases(3, '2026-02');

    expect(dprPeriod($this->viewer, '2026-01-01', '2026-02-28')['region']['filed'])->toBeNull()
        ->and(dprPeriod($this->viewer, '2026-01-01', '2026-01-31')['region']['filed'])->toBe(9);
});

it('hides the smallest shown count too when only one group in the period is hidden', function () {
    dprCases(9, '2026-01');
    dprCases(6, '2026-01', ['lead_office_id' => $this->officeB]);
    dprCases(5, '2026-01', ['lead_office_id' => $this->officeC]);

    $byOffice = dprPeriod($this->viewer, '2026-01-01', '2026-01-31', 'office');
    expect(array_map(fn (array $g): ?int => $g['filed'], $byOffice))->toEqual([
        $this->officeA => 9, $this->officeB => 6, $this->officeC => 5,
    ]);

    dprCases(2, '2026-02', ['lead_office_id' => $this->officeC]);
    dprCases(9, '2026-02');
    dprCases(6, '2026-02', ['lead_office_id' => $this->officeB]);
    $byOffice = dprPeriod($this->viewer, '2026-01-01', '2026-02-28', 'office');
    // C is hidden in February, so in the period; B, the smallest shown, is hidden with it
    expect([$byOffice[$this->officeA]['filed'], $byOffice[$this->officeB]['filed'], $byOffice[$this->officeC]['filed']])->toBe([18, null, null]);
});

it('gives an office head only their offices, and refuses anyone else', function () {
    dprCases(6, '2026-01', ['lead_office_id' => $this->officeB]);
    dprCases(9, '2026-01');

    expect(array_keys(dprPeriod($this->head, '2026-01-01', '2026-01-31', 'office')))->toBe([$this->officeB])
        ->and(dprPeriod($this->head, '2026-01-01', '2026-01-31')['region']['filed'])->toBe(6)
        ->and(fn () => dprPeriod($this->officer, '2026-01-01', '2026-01-31'))->toThrow(DashboardRefused::class)
        ->and(fn () => dprPeriod($this->viewer, '2026-01-01', '2027-01-31'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => dprPeriod($this->viewer, '2026-03-01', '2026-01-31'))->toThrow(InvalidArgumentException::class);
});

it('lists the offices with at least 5 cases of one current root cause in the period', function () {
    dprTag(dprCases(6, '2026-01'), 'dpr_late');
    dprTag(dprCases(4, '2026-01'), 'dpr_rule');
    // retagged: the newest tag counts
    $moved = dprCases(1, '2026-01');
    DB::insert("INSERT INTO cases.root_cause_tags (case_id, code, tagged_by, tagged_role, tagged_at) VALUES (?, 'dpr_late', ?, 'case_officer', now() - interval '1 day')", [$moved[0], $this->granter]);
    dprTag($moved, 'dpr_rule');
    dprTag(dprCases(5, '2026-01', ['lead_office_id' => $this->officeB]), 'dpr_rule');
    dprTag(dprCases(5, '2026-03', ['lead_office_id' => $this->officeB]), 'dpr_late');
    // merged into another case: left out
    $primary = dprCases(1, '2026-01', ['lead_office_id' => $this->officeC])[0];
    dprTag(dprCases(5, '2026-01', ['lead_office_id' => $this->officeC, 'closure_reason' => 'merged', 'state' => 'closed', 'closed_at' => '2026-01-20 09:00:00+03', 'primary_case_id' => $primary]), 'dpr_rule');
    $list = fn (StaffUser $user, string $from = '2026-01-01', string $to = '2026-02-28'): array => test()->asRole('gms_staff', $user->id, fn () => array_map(
        fn (array $row): string => "{$row['office_name']}: {$row['root_cause_label']} {$row['cases']}",
        app(ListRepeatIssueOffices::class)->handle($user, $from, $to),
    ));

    expect($list($this->viewer))->toBe([
        'Synthetic office Dpr A: Synthetic: late 6',
        'Synthetic office Dpr A: Synthetic: rule 5',
        'Synthetic office Dpr B: Synthetic: rule 5',
    ])
        ->and($list($this->head))->toBe(['Synthetic office Dpr B: Synthetic: rule 5'])
        ->and($list($this->head, '2026-01-01', '2026-03-31'))->toBe(['Synthetic office Dpr B: Synthetic: late 5', 'Synthetic office Dpr B: Synthetic: rule 5'])
        ->and(fn () => $list($this->officer))->toThrow(DashboardRefused::class);
});

it('is for gms_staff only', function () {
    foreach (['analytics.dashboard_period(date, date, text)', 'analytics.repeat_issue_offices(date, date)'] as $function) {
        expect(DB::scalar("SELECT has_function_privilege('gms_staff', ?, 'EXECUTE')", [$function]))->toBeTrue($function)
            ->and(DB::scalar("SELECT has_function_privilege('gms_worker', ?, 'EXECUTE')", [$function]))->toBeFalse($function)
            ->and(DB::scalar("SELECT has_function_privilege('public', ?, 'EXECUTE')", [$function]))->toBeFalse($function);
    }
});
