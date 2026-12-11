<?php

use App\Actions\Audit\ExportAuditLog;
use App\Actions\Audit\SearchAuditLog;
use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Domain\Audit\AuditExportTooLarge;
use App\Domain\Audit\AuditLogRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The audit log page and its export (C20; issue #240; Q88). Synthetic
| staff, cases and events only.
*/

/** A member of staff with $role, scoped to the region ($office null) or to $office. */
function aulStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

/**
 * Run $callback as gms_staff for $user, so the audit table's own policy applies.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function aulAs(StaffUser $user, Closure $callback): mixed
{
    return test()->asRole('gms_staff', $user->id, $callback);
}

/**
 * @return list<array<string, mixed>>
 */
function aulSearch(StaffUser $user, ?string $actor = null, ?string $case = null, ?string $action = null, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null, ?int $before = null, int $limit = 50): array
{
    return app(SearchAuditLog::class)->handle($user, $actor, $case, $action, $from, $to, $before, $limit);
}

/** @return list<string> */
function aulActions(array $rows): array
{
    return array_map(fn (array $row): string => $row['action'], $rows);
}

function aulStepUp(StaffUser $user): void
{
    DB::select("SELECT access.record_step_up('audit.export', NULL)");
}

/** The transaction's start: every event a test writes has this time. */
function aulNow(): CarbonImmutable
{
    return CarbonImmutable::parse((string) DB::scalar("SELECT to_char(now() AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"')"));
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Aul');
    $this->approver = $this->staff('Approver Aul');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-AUL-A', 'Synthetic office A') RETURNING id");
    $this->auditor = aulStaff('Auditor Aul', 'auditor');
    $this->dpo = aulStaff('Dpo Aul', 'dpo');
    $this->officer = aulStaff('Officer Aul', 'case_officer', $this->office);
    $this->case = $this->case('HR-2026-AUL01', $this->office);

    $writer = new AuditWriter;
    DB::transaction(function () use ($writer): void {
        $writer->record(AuditEvent::staff($this->officer->id, 'auth.login', role: 'case_officer', sourceIp: '192.0.2.140'));
        $writer->record(AuditEvent::staff($this->officer->id, 'case.note_added', role: 'case_officer', caseId: $this->case, data: ['words' => 12]));
        $writer->record(AuditEvent::staff($this->officer->id, 'casefile.opened', role: 'case_officer', caseId: $this->case));
        $writer->record(AuditEvent::staff($this->officer->id, 'case.state_changed', role: 'case_officer', caseId: $this->case, data: ['to' => 'investigation']));
    });
});

it('lets an auditor and the DPO find a person\'s events, newest first, with their data', function () {
    foreach ([$this->auditor, $this->dpo] as $reviewer) {
        $rows = aulAs($reviewer, fn () => aulSearch($reviewer, actor: $this->officer->id));

        expect(aulActions($rows))->toBe(['case.state_changed', 'casefile.opened', 'case.note_added', 'auth.login'])
            ->and($rows[0])->toMatchArray([
                'actor_kind' => 'staff', 'actor_ref' => $this->officer->id, 'actor_role' => 'case_officer',
                'case_id' => $this->case, 'data' => ['to' => 'investigation'], 'source_ip' => null,
            ])
            ->and($rows[3]['source_ip'])->toBe('192.0.2.140')
            ->and($rows[3]['case_id'])->toBeNull()
            ->and($rows[0]['id'])->toBeGreaterThan($rows[1]['id']);
    }
});

it('refuses the audit log to anyone who is not an auditor or the DPO in force', function () {
    $supervisor = aulStaff('Supervisor Aul', 'supervisor');
    $lapsed = aulStaff('Lapsed Auditor Aul', 'case_officer', $this->office);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from, valid_to)
         VALUES (?, 'auditor', 'region', ?, ?, now() - interval '2 days', now() - interval '1 day')",
        [$lapsed->id, $this->granter, $this->approver],
    );

    foreach ([$this->officer, $supervisor, $lapsed] as $user) {
        expect(fn () => aulAs($user, fn () => aulSearch($user)))->toThrow(AuditLogRefused::class)
            ->and(fn () => aulAs($user, fn () => app(ExportAuditLog::class)->handle($user, aulNow(), aulNow()->addDay())))
            ->toThrow(AuditLogRefused::class);
    }
});

it('filters by case, by an exact action and by an action prefix', function () {
    $rows = aulAs($this->auditor, fn () => [
        'case' => aulActions(aulSearch($this->auditor, case: $this->case)),
        'exact' => aulActions(aulSearch($this->auditor, actor: $this->officer->id, action: 'case.note_added')),
        'prefix' => aulActions(aulSearch($this->auditor, actor: $this->officer->id, action: 'case')),
        'none' => aulActions(aulSearch($this->auditor, actor: $this->officer->id, action: 'case.note')),
        'like' => aulActions(aulSearch($this->auditor, actor: $this->officer->id, action: 'c_se%')),
    ]);

    expect($rows)->toBe([
        'case' => ['case.state_changed', 'casefile.opened', 'case.note_added'],
        'exact' => ['case.note_added'],
        'prefix' => ['case.state_changed', 'case.note_added'],
        'none' => [],
        'like' => [],
    ]);
});

it('filters by time, the start included and the end left out', function () {
    $now = aulNow();
    $count = fn (?CarbonImmutable $from, ?CarbonImmutable $to): int => count(aulSearch($this->auditor, actor: $this->officer->id, from: $from, to: $to));

    expect(aulAs($this->auditor, fn () => [
        $count($now, null), $count($now->addSecond(), null), $count(null, $now), $count(null, $now->addSecond()),
        $count($now, $now->addSecond()), $count($now, $now),
    ]))->toBe([4, 0, 0, 4, 4, 0]);
});

it('pages through the events with the last id seen', function () {
    [$first, $second, $third] = aulAs($this->auditor, function () {
        $first = aulSearch($this->auditor, actor: $this->officer->id, limit: 3);
        $second = aulSearch($this->auditor, actor: $this->officer->id, before: $first[2]['id'], limit: 3);
        $third = aulSearch($this->auditor, actor: $this->officer->id, before: $second[0]['id'], limit: 3);

        return [$first, $second, $third];
    });

    expect(aulActions($first))->toBe(['case.state_changed', 'casefile.opened', 'case.note_added'])
        ->and(aulActions($second))->toBe(['auth.login'])
        ->and($third)->toBe([]);
});

it('refuses a page outside 1 to 200 events and a range that ends before it starts', function (int $limit, int $toOffset) {
    expect(fn () => aulAs($this->auditor, fn () => aulSearch($this->auditor, from: aulNow(), to: aulNow()->addSeconds($toOffset), limit: $limit)))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'no events' => [0, 1],
    'too many' => [SearchAuditLog::MAX_PAGE + 1, 1],
    'backwards' => [50, -1],
]);

it('refuses a page with no size', function () {
    $state = aulAs($this->auditor, function (): string {
        try {
            DB::select('SELECT * FROM audit.search_events(NULL, NULL, NULL, NULL, NULL, NULL, NULL)');
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return '';
    });

    expect($state)->toBe('22023');
});

it('takes a page of exactly 200 events, and an empty range', function () {
    expect(aulAs($this->auditor, fn () => count(aulSearch($this->auditor, actor: $this->officer->id, limit: 200))))->toBe(4)
        ->and(aulAs($this->auditor, fn () => count(aulSearch($this->auditor, from: aulNow(), to: aulNow()))))->toBe(0);
});

it('hides the events of a case the reviewer is excluded from, and of a case outside their scope', function () {
    $otherOffice = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-AUL-B', 'Synthetic office B') RETURNING id");
    $scopedDpo = aulStaff('Office Dpo Aul', 'dpo', $otherOffice);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->case, $this->auditor->id]);

    $exported = aulAs($this->auditor, function () {
        aulStepUp($this->auditor);

        return app(ExportAuditLog::class)->handle($this->auditor, aulNow(), aulNow()->addDay(), $this->officer->id);
    });

    expect(aulAs($this->auditor, fn () => aulActions(aulSearch($this->auditor, actor: $this->officer->id))))->toBe(['auth.login'])
        ->and(substr_count($exported, "\n"))->toBe(2)
        ->and($exported)->toContain(',auth.login,')
        ->and(aulAs($this->auditor, fn () => aulSearch($this->auditor, case: $this->case)))->toBe([])
        ->and(aulAs($scopedDpo, fn () => aulActions(aulSearch($scopedDpo, actor: $this->officer->id))))->toBe(['auth.login'])
        ->and(aulAs($this->dpo, fn () => count(aulSearch($this->dpo, case: $this->case))))->toBe(3);
});

it('exports a range as CSV, oldest first, after a step-up, and puts the export on the log', function () {
    [$csv, $exported, $unused] = aulAs($this->auditor, function () {
        aulStepUp($this->auditor);
        $csv = app(ExportAuditLog::class)->handle($this->auditor, aulNow()->subDay(), aulNow()->addDay(), $this->officer->id, null, 'case');
        $exported = DB::selectOne("SELECT actor_kind, actor_ref, case_id, data FROM audit.events WHERE action = 'audit.exported' ORDER BY id DESC LIMIT 1");
        $unused = (int) DB::scalar("SELECT count(*) FROM access.step_up_grants WHERE staff_user_id = ? AND action = 'audit.export' AND used_at IS NULL", [$this->auditor->id]);

        return [$csv, $exported, $unused];
    });

    $lines = array_map(fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", rtrim($csv, "\n")));

    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toBe(['id', 'occurred_at', 'actor_kind', 'actor_ref', 'actor_role', 'action', 'case_id', 'subject', 'data', 'source_ip'])
        ->and(array_column($lines, 5))->toBe(['action', 'case.note_added', 'case.state_changed'])
        ->and((int) $lines[1][0])->toBeLessThan((int) $lines[2][0])
        ->and($lines[1][3])->toBe($this->officer->id)
        ->and($lines[1][6])->toBe($this->case)
        ->and(json_decode($lines[2][8], true))->toBe(['to' => 'investigation'])
        ->and($exported->actor_kind)->toBe('staff')
        ->and($exported->actor_ref)->toBe($this->auditor->id)
        ->and($exported->case_id)->toBeNull()
        ->and(json_decode($exported->data, true))->toEqual([
            'from' => aulNow()->subDay()->format(SearchAuditLog::TIME_FORMAT), 'to' => aulNow()->addDay()->format(SearchAuditLog::TIME_FORMAT),
            'actor' => $this->officer->id, 'case_id' => null, 'action' => 'case', 'rows' => 2,
        ])
        ->and($unused)->toBe(0);
});

it('needs a fresh step-up for each export, for audit.export and no case', function () {
    expect(fn () => aulAs($this->dpo, fn () => app(ExportAuditLog::class)->handle($this->dpo, aulNow(), aulNow()->addDay())))
        ->toThrow(StepUpRequired::class);

    $second = aulAs($this->dpo, function () {
        aulStepUp($this->dpo);
        app(ExportAuditLog::class)->handle($this->dpo, aulNow(), aulNow()->addDay());

        try {
            app(ExportAuditLog::class)->handle($this->dpo, aulNow(), aulNow()->addDay());
        } catch (StepUpRequired $e) {
            return $e;
        }

        return null;
    });
    $wrong = aulAs($this->dpo, function () {
        DB::select("SELECT access.record_step_up('audit.export', ?::uuid)", [$this->case]);
        DB::select("SELECT access.record_step_up('audit.exports', NULL)");

        try {
            app(ExportAuditLog::class)->handle($this->dpo, aulNow(), aulNow()->addDay());
        } catch (StepUpRequired $e) {
            return $e;
        }

        return null;
    });

    expect($second)->toBeInstanceOf(StepUpRequired::class)
        ->and($second?->action)->toBe('audit.export')
        ->and($second?->caseId)->toBeNull()
        ->and($wrong)->toBeInstanceOf(StepUpRequired::class);
});

it('refuses an export without a range of at most 31 days, before spending the step-up', function (int $fromDays, int $toDays) {
    $unused = aulAs($this->auditor, function () use ($fromDays, $toDays) {
        aulStepUp($this->auditor);

        try {
            app(ExportAuditLog::class)->handle($this->auditor, aulNow()->addDays($fromDays), aulNow()->addDays($toDays));
        } catch (InvalidArgumentException) {
            return (int) DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE staff_user_id = ? AND used_at IS NULL', [$this->auditor->id]);
        }

        return -1;
    });

    expect($unused)->toBe(1);
})->with([
    'empty' => [0, 0],
    'backwards' => [1, 0],
    'longer than 31 days' => [-31, 1],
]);

it('takes a range of exactly 31 days', function () {
    $csv = aulAs($this->auditor, function () {
        aulStepUp($this->auditor);

        return app(ExportAuditLog::class)->handle($this->auditor, aulNow()->subDays(31)->addSecond(), aulNow()->addSecond(), $this->officer->id);
    });

    expect(substr_count($csv, "\n"))->toBe(5);
});

it('exports 10 000 events, and refuses more, keeping neither the export event nor the spent step-up', function () {
    DB::select("SELECT audit.append('system', NULL, NULL, 'aul.bulk', NULL, NULL, '{}', NULL) FROM generate_series(1, 10000)");

    $lines = aulAs($this->auditor, function () {
        aulStepUp($this->auditor);

        return substr_count(app(ExportAuditLog::class)->handle($this->auditor, aulNow(), aulNow()->addDay(), action: 'aul'), "\n");
    });

    DB::select("SELECT audit.append('system', NULL, NULL, 'aul.bulk', NULL, NULL, '{}', NULL)");

    [$refused, $exported, $unused] = aulAs($this->auditor, function () {
        aulStepUp($this->auditor);
        try {
            app(ExportAuditLog::class)->handle($this->auditor, aulNow(), aulNow()->addDay(), action: 'aul');
            $refused = null;
        } catch (AuditExportTooLarge $e) {
            $refused = $e;
        }

        return [
            $refused,
            (int) DB::scalar("SELECT count(*) FROM audit.events WHERE action = 'audit.exported'"),
            (int) DB::scalar('SELECT count(*) FROM access.step_up_grants WHERE staff_user_id = ? AND used_at IS NULL', [$this->auditor->id]),
        ];
    });

    $narrowed = aulAs($this->auditor, function () {
        $export = function (...$filters): int {
            aulStepUp($this->auditor);

            return substr_count(app(ExportAuditLog::class)->handle($this->auditor, ...$filters), "\n");
        };

        return [
            'actor' => $export(aulNow(), aulNow()->addDay(), $this->officer->id),
            'case' => $export(aulNow(), aulNow()->addDay(), caseId: $this->case),
            'before' => $export(aulNow()->subDays(2), aulNow()->subDay(), action: 'aul'),
            'until now' => $export(aulNow()->subDay(), aulNow(), $this->officer->id),
        ];
    });

    expect($lines)->toBe(10001)
        ->and($narrowed)->toBe(['actor' => 5, 'case' => 4, 'before' => 1, 'until now' => 1])
        ->and($refused)->toBeInstanceOf(AuditExportTooLarge::class)
        ->and($exported)->toBe(0)
        ->and($unused)->toBe(1);
});

it('runs both functions as the caller, for gms_staff only', function () {
    foreach (['audit.search_events(uuid, uuid, text, timestamptz, timestamptz, bigint, integer)', 'audit.export_events(timestamptz, timestamptz, uuid, uuid, text)'] as $function) {
        expect(DB::scalar("SELECT prosecdef FROM pg_proc WHERE oid = '{$function}'::regprocedure"))->toBeFalse();
        foreach (['gms_staff' => true, 'gms_citizen' => false, 'gms_worker' => false, 'gms_report' => false, 'gms_audit' => false, 'public' => false] as $role => $allowed) {
            expect(DB::scalar('SELECT has_function_privilege(?, ?, \'EXECUTE\')', [$role, $function]))->toBe($allowed, "{$role} on {$function}");
        }
    }
});
