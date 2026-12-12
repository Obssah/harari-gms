<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\CaseTaskNotFound;
use App\Domain\Cases\CaseTaskRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Tasks, hearings and field visits on a case (screen C05e; issue #335;
 * Q128). Someone who handles cases adds one for a colleague who sees the
 * case, due on a day; a hearing has a start time and a place, a field
 * visit a place. The assignee, a supervisor or an office head marks it
 * done (a hearing or a field visit says what came of it); whoever added
 * it, a supervisor or an office head cancels it with a reason. The rules
 * are in the cases.*_case_task functions.
 */
final class CaseTasks
{
    public const KINDS = ['task', 'hearing', 'field_visit'];

    /**
     * The tasks of a case the person sees: open ones first, soonest due,
     * then closed ones, most recently closed first.
     *
     * @return list<array{id: string, kind: string, title: ?string, assignee_id: string, assignee_name: string, due_on: string, starts_at: ?string, place: ?string, status: string, overdue: bool, outcome: ?string, created_by: string, created_at: string, closed_by: ?string, closed_at: ?string}>
     *
     * @throws CaseNotFound
     */
    public function forCase(StaffUser $user, string $caseId): array
    {
        if (! self::isUuid($caseId)) {
            throw new CaseNotFound('No such case.');
        }

        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT count(*) FROM cases.cases WHERE id = ?::uuid', [$caseId]) === 0) {
                throw new CaseNotFound('No such case.');
            }

            return self::rows(DB::select(self::SELECT.' WHERE t.case_id = ?::uuid'.self::ORDER, [$caseId]));
        });
    }

    /**
     * The person's own open tasks on the cases they see, soonest due first.
     *
     * @return list<array{id: string, case_id: string, reference: string, kind: string, title: ?string, due_on: string, starts_at: ?string, place: ?string, overdue: bool}>
     */
    public function mine(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{id: string, case_id: string, reference: string, kind: string, title: ?string, due_on: string, starts_at: ?string, place: ?string, overdue: bool}> $rows */
            $rows = DB::select(
                "SELECT t.id, t.case_id, c.reference, t.kind, t.title, t.due_on::text AS due_on, t.starts_at, t.place,
                        t.due_on < (now() AT TIME ZONE 'Africa/Addis_Ababa')::date AS overdue
                 FROM cases.tasks t
                 JOIN cases.cases c ON c.id = t.case_id
                 WHERE t.assignee_staff_id = access.current_staff_id() AND t.status = 'open'
                 ORDER BY t.due_on, t.starts_at NULLS LAST, t.id",
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'case_id' => $row->case_id,
                'reference' => $row->reference,
                'kind' => $row->kind,
                'title' => $row->title,
                'due_on' => $row->due_on,
                'starts_at' => $row->starts_at,
                'place' => $row->place,
                'overdue' => $row->overdue,
            ], $rows);
        });
    }

    /**
     * The colleagues the person may give a task on the case: active staff
     * who handle cases and see it, by name (cases.task_assignees).
     *
     * @return array<string, string> id => name
     *
     * @throws CaseNotFound|CaseTaskRefused
     */
    public function assignees(StaffUser $user, string $caseId): array
    {
        if (! self::isUuid($caseId)) {
            throw new CaseNotFound('No such case.');
        }

        /** @var list<object{staff_user_id: string, name: string}> $rows */
        $rows = $this->call($user, fn (): array => DB::select('SELECT staff_user_id, name FROM cases.task_assignees(?::uuid)', [$caseId]));

        return array_column(array_map(fn (object $row): array => ['id' => $row->staff_user_id, 'name' => $row->name], $rows), 'name', 'id');
    }

    /**
     * @param  ?string  $dueOn  Y-m-d; for a hearing, null or the day it starts
     * @param  ?string  $startsAt  a hearing's start time (ISO 8601 with offset); null for other kinds
     * @return string the task's id
     *
     * @throws CaseNotFound|CaseTaskRefused|InvalidArgumentException
     */
    public function add(StaffUser $user, string $caseId, string $kind, string $title, string $assigneeId, ?string $dueOn,
        ?string $startsAt = null, ?string $place = null, ?string $sourceIp = null): string
    {
        if (! self::isUuid($caseId)) {
            throw new CaseNotFound('No such case.');
        }
        if (! self::isUuid($assigneeId)) {
            throw new InvalidArgumentException('A task is for active staff who handle cases and can see the case.');
        }

        return $this->call($user, fn (): string => (string) DB::scalar(
            'SELECT cases.add_case_task(?::uuid, ?, ?, ?::uuid, ?::date, ?::timestamptz, ?, ?::inet)',
            [$caseId, $kind, $title, $assigneeId, $dueOn, $startsAt, $place, $sourceIp],
        ));
    }

    /**
     * @throws CaseTaskNotFound|CaseTaskRefused|InvalidArgumentException
     */
    public function complete(StaffUser $user, string $taskId, ?string $outcome = null, ?string $sourceIp = null): void
    {
        self::mustBeTaskId($taskId);
        $this->call($user, fn (): mixed => DB::select(
            'SELECT cases.complete_case_task(?::uuid, ?, ?::inet)', [$taskId, $outcome, $sourceIp],
        ));
    }

    /**
     * @throws CaseTaskNotFound|CaseTaskRefused|InvalidArgumentException
     */
    public function cancel(StaffUser $user, string $taskId, string $reason, ?string $sourceIp = null): void
    {
        self::mustBeTaskId($taskId);
        $this->call($user, fn (): mixed => DB::select(
            'SELECT cases.cancel_case_task(?::uuid, ?, ?::inet)', [$taskId, $reason, $sourceIp],
        ));
    }

    private const SELECT = "SELECT t.id, t.kind, t.title, t.assignee_staff_id AS assignee_id, u.name AS assignee_name,
                                   t.due_on::text AS due_on, t.starts_at, t.place, t.status,
                                   t.status = 'open' AND t.due_on < (now() AT TIME ZONE 'Africa/Addis_Ababa')::date AS overdue,
                                   t.outcome, t.created_by, t.created_at, t.closed_by, t.closed_at
                            FROM cases.tasks t
                            JOIN access.staff_users u ON u.id = t.assignee_staff_id";

    private const ORDER = " ORDER BY CASE WHEN t.status = 'open' THEN t.due_on END,
                                     CASE WHEN t.status = 'open' THEN t.starts_at END, t.closed_at DESC, t.id";

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array{id: string, kind: string, title: ?string, assignee_id: string, assignee_name: string, due_on: string, starts_at: ?string, place: ?string, status: string, overdue: bool, outcome: ?string, created_by: string, created_at: string, closed_by: ?string, closed_at: ?string}>
     */
    private static function rows(array $rows): array
    {
        /** @var list<object{id: string, kind: string, title: ?string, assignee_id: string, assignee_name: string, due_on: string, starts_at: ?string, place: ?string, status: string, overdue: bool, outcome: ?string, created_by: string, created_at: string, closed_by: ?string, closed_at: ?string}> $rows */
        return array_map(fn (object $row): array => [
            'id' => $row->id,
            'kind' => $row->kind,
            'title' => $row->title,
            'assignee_id' => $row->assignee_id,
            'assignee_name' => $row->assignee_name,
            'due_on' => $row->due_on,
            'starts_at' => $row->starts_at,
            'place' => $row->place,
            'status' => $row->status,
            'overdue' => $row->overdue,
            'outcome' => $row->outcome,
            'created_by' => $row->created_by,
            'created_at' => $row->created_at,
            'closed_by' => $row->closed_by,
            'closed_at' => $row->closed_at,
        ], $rows);
    }

    private static function mustBeTaskId(string $id): void
    {
        if (! self::isUuid($id)) {
            throw new CaseTaskNotFound('No task has that id.');
        }
    }

    private static function isUuid(string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function call(StaffUser $user, Closure $callback): mixed
    {
        try {
            return StaffContext::run($user->id, $callback);
        } catch (QueryException $e) {
            $message = (string) ($e->errorInfo[2] ?? '');

            throw match ($e->getCode()) {
                'P0002' => str_contains($message, 'no such case')
                    ? new CaseNotFound('No such case.', previous: $e)
                    : new CaseTaskNotFound('No task has that id.', previous: $e),
                '42501' => new CaseTaskRefused(match (true) {
                    str_contains($message, 'completes') => 'The assignee, a supervisor or an office head completes a task.',
                    str_contains($message, 'cancels') => 'Whoever added the task, a supervisor or an office head cancels it.',
                    default => 'Only the staff who handle cases add tasks.',
                }, previous: $e),
                '55000' => new CaseTaskRefused(str_contains($message, 'already')
                    ? 'The task is already done or cancelled.'
                    : 'Tasks are added while the case is being worked on.', previous: $e),
                '22023', '22007', '22008' => new InvalidArgumentException(match (true) {
                    str_contains($message, 'assignee') || str_contains($message, 'active staff') => 'A task is for active staff who handle cases and can see the case.',
                    str_contains($message, 'due') => 'A task is due today or later; a hearing is due on the day it starts.',
                    str_contains($message, 'start time') || str_contains($message, 'place') => 'A hearing has a start time and a place; a field visit has a place; places have 3 to 200 characters.',
                    str_contains($message, 'came of it') || str_contains($message, 'outcome') => 'A hearing or a field visit says what came of it, in 3 to 2000 characters.',
                    str_contains($message, 'reason') => 'A cancelled task gives a reason of 3 to 2000 characters.',
                    str_contains($message, 'title') => 'A task has a title of 3 to 200 characters.',
                    default => 'A task is a task, a hearing or a field visit, with a valid date.',
                }, previous: $e),
                default => $e,
            };
        }
    }
}
