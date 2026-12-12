<?php

use App\Actions\Cases\LinkCases;
use App\Actions\Cases\ListLinkedCases;
use App\Actions\Cases\UnlinkCases;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Linked cases (issue #220; staff-console-map.md C08 LinkCases;
| data-model.md §3.1; Q78). Synthetic staff and cases only.
*/

const CLK_OFFICE = '00000000-0000-7000-8000-000000000ee1';

const CLK_OTHER_OFFICE = '00000000-0000-7000-8000-000000000ee2';

/** A member of staff with $role, scoped to the region, or to one office. */
function clkStaff(string $name, string $role, ?string $office = null): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        'INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $role, $office === null ? 'region' : 'office', $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$id, $office]);

    return StaffUser::query()->findOrFail($id);
}

function clkLink(StaffUser $user, string $a, string $b, string $reason = 'Same water point, same week.'): string
{
    return app(LinkCases::class)->handle($user, $a, $b, $reason, '192.0.2.83');
}

function clkUnlink(StaffUser $user, string $link, string $reason = 'Not the same water point after all.'): void
{
    app(UnlinkCases::class)->handle($user, $link, $reason, '192.0.2.84');
}

/**
 * The related cases of $case as $user sees them, under the staff role and its row security.
 *
 * @return list<array<string, mixed>>
 */
function clkList(StaffUser $user, string $case): array
{
    return test()->asRole('gms_staff', $user->id, fn () => app(ListLinkedCases::class)->handle($user, $case));
}

/** The error of a statement run in its own savepoint, so the test's transaction goes on; '' if none. */
function clkError(Closure $statement): string
{
    try {
        DB::transaction($statement);

        return '';
    } catch (QueryException $e) {
        return $e->getMessage();
    }
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Clk');
    $this->approver = $this->staff('Approver Clk');
    $this->a = $this->case('HR-2026-CLK01', CLK_OFFICE);
    $this->b = $this->case('HR-2026-CLK02', CLK_OFFICE);
    $this->supervisor = clkStaff('Supervisor Clk', 'supervisor');
    $this->officer = clkStaff('Officer Clk', 'case_officer');
});

it('lets a supervisor link two cases, seen from either side, and audits it on both', function () {
    $id = clkLink($this->supervisor, $this->a, $this->b, "  Same water point, same week.\n");

    expect(DB::selectOne('SELECT case_id, linked_case_id, kind, reason, created_by FROM cases.case_links WHERE id = ?', [$id]))
        ->toEqual((object) ['case_id' => $this->a, 'linked_case_id' => $this->b, 'kind' => 'link', 'reason' => 'Same water point, same week.', 'created_by' => $this->supervisor->id])
        ->and(DB::select("SELECT actor_ref, actor_role, case_id, subject, data, host(source_ip) AS ip FROM audit.events WHERE action = 'case.linked' ORDER BY id"))
        ->toEqual([
            (object) ['actor_ref' => $this->supervisor->id, 'actor_role' => 'supervisor', 'case_id' => $this->a, 'subject' => 'cases.case_links:'.$id, 'data' => '{}', 'ip' => '192.0.2.83'],
            (object) ['actor_ref' => $this->supervisor->id, 'actor_role' => 'supervisor', 'case_id' => $this->b, 'subject' => 'cases.case_links:'.$id, 'data' => '{}', 'ip' => '192.0.2.83'],
        ]);

    $fromA = clkList($this->officer, $this->a);
    expect($fromA)->toHaveCount(1)
        ->and($fromA[0])->toMatchArray([
            'id' => $id, 'kind' => 'link', 'case_id' => $this->b, 'reference' => 'HR-2026-CLK02', 'state' => 'registered',
            'reason' => 'Same water point, same week.', 'created_by' => $this->supervisor->id, 'created_by_name' => 'Supervisor Clk',
        ])
        ->and(array_keys($fromA[0]))->toBe(['id', 'kind', 'case_id', 'reference', 'state', 'reason', 'created_by', 'created_by_name', 'created_at'])
        ->and(clkList($this->officer, $this->b)[0])->toMatchArray(['id' => $id, 'case_id' => $this->a, 'reference' => 'HR-2026-CLK01']);
});

it('lists related cases oldest first, and only the open links of that case', function () {
    $c = $this->case('HR-2026-CLK03', CLK_OFFICE);
    $d = $this->case('HR-2026-CLK04', CLK_OFFICE);
    $first = clkLink($this->supervisor, $this->a, $this->b);
    $second = clkLink($this->supervisor, $c, $this->a);
    $removed = clkLink($this->supervisor, $this->a, $d);
    clkUnlink($this->supervisor, $removed);
    clkLink($this->supervisor, $c, $d);
    // All three pairs of a, b and c: two of them always share an end.
    $third = clkLink($this->supervisor, $this->b, $c);

    expect(array_column(clkList($this->officer, $this->a), 'id'))->toBe([$first, $second])
        ->and(array_column(clkList($this->officer, $this->a), 'case_id'))->toBe([$this->b, $c])
        ->and(array_column(clkList($this->officer, $this->b), 'id'))->toBe([$first, $third])
        ->and(fn () => clkList($this->officer, '00000000-0000-7000-8000-000000000999'))->toThrow(CaseNotFound::class);
});

it('never shows a link to a case hidden from the person', function () {
    $hidden = $this->case('HR-2026-CLK05', CLK_OTHER_OFFICE);
    $excludedFrom = $this->case('HR-2026-CLK06', CLK_OFFICE);
    $local = clkStaff('Local Officer Clk', 'case_officer', CLK_OFFICE);
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$excludedFrom, $local->id]);
    clkLink($this->supervisor, $this->a, $hidden);
    clkLink($this->supervisor, $excludedFrom, $this->a);

    expect(clkList($local, $this->a))->toBe([])
        ->and(clkList($this->officer, $this->a))->toHaveCount(2)
        ->and(test()->asRole('gms_staff', $local->id, fn () => DB::scalar('SELECT count(*) FROM cases.case_links')))->toBe(0)
        ->and(fn () => clkList($local, $hidden))->toThrow(CaseNotFound::class);
});

it('lets only a supervisor who sees both cases link them, once, with a reason', function () {
    $head = clkStaff('Office Head Clk', 'office_head');
    $local = clkStaff('Local Supervisor Clk', 'supervisor', CLK_OFFICE);
    $excluded = clkStaff('Excluded Supervisor Clk', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->b, $excluded->id]);
    $elsewhere = $this->case('HR-2026-CLK07', CLK_OTHER_OFFICE);
    $gone = $this->case('HR-2026-CLK08', CLK_OFFICE);
    DB::update('UPDATE cases.cases SET tombstoned_at = now() WHERE id = ?', [$gone]);

    expect(fn () => clkLink($this->officer, $this->a, $this->b))->toThrow(TransitionRefused::class)
        ->and(fn () => clkLink($head, $this->a, $this->b))->toThrow(TransitionRefused::class)
        ->and(fn () => clkLink($local, $this->a, $elsewhere))->toThrow(CaseNotFound::class)
        ->and(fn () => clkLink($local, $elsewhere, $this->a))->toThrow(CaseNotFound::class)
        ->and(fn () => clkLink($excluded, $this->a, $this->b))->toThrow(CaseNotFound::class)
        ->and(fn () => clkLink($excluded, $this->b, $this->a))->toThrow(CaseNotFound::class)
        ->and(fn () => clkLink($this->supervisor, $this->a, $gone))->toThrow(CaseNotFound::class)
        ->and(fn () => clkLink($this->supervisor, $gone, $this->a))->toThrow(CaseNotFound::class)
        ->and(fn () => clkLink($this->supervisor, $this->a, '00000000-0000-7000-8000-000000000999'))->toThrow(CaseNotFound::class)
        ->and(fn () => clkLink($this->supervisor, '00000000-0000-7000-8000-000000000999', $this->a))->toThrow(CaseNotFound::class)
        ->and(fn () => clkLink($this->supervisor, $this->a, $this->a))->toThrow(InvalidArgumentException::class)
        ->and(fn () => clkLink($this->supervisor, $this->a, $this->b, " \t\n"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => clkLink($this->supervisor, $this->a, $this->b, str_repeat('x', 1001)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->asRole('gms_staff', null, fn () => DB::scalar('SELECT cases.link_cases(?::uuid, ?::uuid, ?, NULL)', [$this->a, $this->b, 'A reason.'])))
        ->toThrow(QueryException::class, 'no such case')
        ->and(DB::scalar('SELECT count(*) FROM cases.case_links'))->toBe(0);

    clkLink($local, $this->a, $this->b, str_repeat('x', 1000));

    expect(fn () => clkLink($this->supervisor, $this->a, $this->b))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => clkLink($this->supervisor, $this->b, $this->a))->toThrow(TransitionNotAllowed::class);
});

it('lets a supervisor who sees both cases remove a link once, with a reason, and link them again later', function () {
    $id = clkLink($this->supervisor, $this->a, $this->b);
    $head = clkStaff('Office Head Clk', 'office_head');
    $excluded = clkStaff('Excluded Supervisor Clk', 'supervisor');
    DB::insert("INSERT INTO cases.case_exclusions (case_id, staff_id, source) VALUES (?, ?, 'manual')", [$this->b, $excluded->id]);

    expect(fn () => clkUnlink($this->officer, $id))->toThrow(TransitionRefused::class)
        ->and(fn () => clkUnlink($head, $id))->toThrow(TransitionRefused::class)
        ->and(fn () => clkUnlink($excluded, $id))->toThrow(CaseNotFound::class)
        ->and(fn () => clkUnlink($this->supervisor, '00000000-0000-7000-8000-000000000999'))->toThrow(CaseNotFound::class)
        ->and(fn () => clkUnlink($this->supervisor, $id, ' '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => clkUnlink($this->supervisor, $id, str_repeat('x', 1001)))->toThrow(InvalidArgumentException::class);

    DB::update("UPDATE cases.case_exclusions SET case_id = ? WHERE staff_id = ? AND source = 'manual'", [$this->a, $excluded->id]);
    expect(fn () => clkUnlink($excluded, $id))->toThrow(CaseNotFound::class)
        ->and(DB::scalar('SELECT removed_at FROM cases.case_links WHERE id = ?', [$id]))->toBeNull();

    clkUnlink($this->supervisor, $id, "  Not the same water point after all.\n");

    expect(DB::selectOne('SELECT removed_by, remove_reason, removed_at IS NOT NULL AS removed FROM cases.case_links WHERE id = ?', [$id]))
        ->toEqual((object) ['removed_by' => $this->supervisor->id, 'remove_reason' => 'Not the same water point after all.', 'removed' => true])
        ->and(DB::select("SELECT case_id, subject, actor_role, host(source_ip) AS ip FROM audit.events WHERE action = 'case.unlinked' ORDER BY id"))->toEqual([
            (object) ['case_id' => $this->a, 'subject' => 'cases.case_links:'.$id, 'actor_role' => 'supervisor', 'ip' => '192.0.2.84'],
            (object) ['case_id' => $this->b, 'subject' => 'cases.case_links:'.$id, 'actor_role' => 'supervisor', 'ip' => '192.0.2.84'],
        ])
        ->and(clkList($this->officer, $this->a))->toBe([])
        ->and(fn () => clkUnlink($this->supervisor, $id))->toThrow(TransitionNotAllowed::class)
        ->and(fn () => clkUnlink($this->supervisor, $id, ' '))->toThrow(TransitionNotAllowed::class)
        ->and(clkLink($this->supervisor, $this->b, $this->a))->not->toBe($id);
});

it('keeps a link: never deleted, its facts never changed, removed once', function () {
    $id = clkLink($this->supervisor, $this->a, $this->b);
    $c = $this->case('HR-2026-CLK09', CLK_OFFICE);
    $set = fn (string $assignment, array $bindings = []): string => clkError(fn () => DB::update("UPDATE cases.case_links SET {$assignment} WHERE id = ?", [...$bindings, $id]));

    expect(clkError(fn () => DB::delete('DELETE FROM cases.case_links WHERE id = ?', [$id])))->toContain('never deleted')
        ->and($set('case_id = ?', [$c]))->toContain('only removed, once')
        ->and($set('linked_case_id = ?', [$c]))->toContain('only removed, once')
        ->and($set("reason = 'Another.'"))->toContain('only removed, once')
        ->and($set('created_by = ?', [$this->officer->id]))->toContain('only removed, once')
        ->and($set("created_at = created_at - interval '1 day'"))->toContain('only removed, once')
        ->and($set("removed_by = ?, removed_at = clock_timestamp(), remove_reason = 'Gone.'", [$this->supervisor->id]))->toBe('')
        ->and($set("remove_reason = 'Again.'"))->toContain('only removed, once');

    $insert = fn (string $a, string $b, string $columns = '', string $values = '', array $bindings = []): string => clkError(fn () => DB::insert(
        "INSERT INTO cases.case_links (case_id, linked_case_id, reason, created_by{$columns}) VALUES (?, ?, ?, ?{$values})",
        [$a, $b, 'A reason.', $this->supervisor->id, ...$bindings],
    ));
    expect($insert($this->a, $this->a))->toContain('case_links_not_to_itself')
        ->and(clkError(fn () => DB::insert("INSERT INTO cases.case_links (case_id, linked_case_id, reason, created_by) VALUES (?, ?, ' ', ?)", [$this->a, $c, $this->supervisor->id])))
        ->toContain('case_links_reason_check')
        ->and($insert($this->a, $c, ', kind', ", 'merged_into'"))->toContain('case_links_kind_check')
        ->and($insert($this->a, $c, ', removed_by, removed_at', ', ?, clock_timestamp()', [$this->supervisor->id]))->toContain('"case_links_removed"')
        ->and($insert($this->a, $c, ', removed_at, remove_reason', ", clock_timestamp(), 'r'"))->toContain('"case_links_removed"')
        ->and($insert($this->a, $c, ', removed_by, removed_at, remove_reason', ", ?, clock_timestamp(), ' '", [$this->supervisor->id]))->toContain('case_links_remove_reason_check')
        ->and($insert($this->a, $c))->toBe('')
        ->and($insert($c, $this->a))->toContain('case_links_one_open')
        ->and($insert($this->a, $this->b))->toBe('');
});

it('lets only staff link, unlink or read links', function () {
    $roles = "SELECT r.rolname FROM pg_roles r WHERE r.rolname IN ('gms_citizen', 'gms_staff', 'gms_worker', 'gms_audit', 'gms_report') AND ";
    $callers = fn (string $function): array => array_column(DB::select($roles."has_function_privilege(r.rolname, ?, 'EXECUTE') ORDER BY 1", [$function]), 'rolname');

    expect($callers('cases.link_cases(uuid, uuid, text, inet)'))->toBe(['gms_staff'])
        ->and($callers('cases.unlink_cases(uuid, text, inet)'))->toBe(['gms_staff'])
        ->and(array_column(DB::select($roles."has_table_privilege(r.rolname, 'cases.case_links', 'SELECT') ORDER BY 1"), 'rolname'))->toBe(['gms_staff'])
        ->and(DB::select($roles."(has_table_privilege(r.rolname, 'cases.case_links', 'INSERT') OR has_table_privilege(r.rolname, 'cases.case_links', 'UPDATE') OR has_table_privilege(r.rolname, 'cases.case_links', 'DELETE'))"))->toBe([]);
});
