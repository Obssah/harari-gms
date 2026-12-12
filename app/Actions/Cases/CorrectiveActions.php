<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\CorrectiveActionNotFound;
use App\Domain\Cases\CorrectiveActionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Corrective actions tracked to completion (staff-console-map.md C16,
 * TrackCorrectiveAction; FM-082; issue #309; Q115). A supervisor or office
 * head of an office opens an action for a root cause, with an owner who
 * works there and a due date, changes the owner or the due date, and
 * closes it as done or dropped with an outcome. The owner, a supervisor or
 * an office head links the cases it answers. The rules are in the
 * cases.*_corrective_action functions.
 */
final class CorrectiveActions
{
    public const CLOSED_AS = ['done', 'dropped'];

    /**
     * The actions of the offices the person's scope covers: open ones first,
     * soonest due, then closed ones, most recently closed first.
     *
     * @return list<array{id: string, office_id: string, office_name: string, root_cause_code: string, root_cause_label: string, title: string, details: string, owner_id: string, due_on: string, status: string, overdue: bool, outcome: ?string, opened_by: string, opened_at: string, closed_by: ?string, closed_at: ?string, cases: int}>
     */
    public function list(StaffUser $user, bool $openOnly = false): array
    {
        return StaffContext::run($user->id, function () use ($openOnly): array {
            /** @var list<object{id: string, office_id: string, office_name: string, root_cause_code: string, root_cause_label: string, title: string, details: string, owner_id: string, due_on: string, status: string, overdue: bool, outcome: ?string, opened_by: string, opened_at: string, closed_by: ?string, closed_at: ?string, cases: int}> $rows */
            $rows = DB::select(
                "SELECT a.id, a.office_id, o.name AS office_name, a.root_cause_code, r.label AS root_cause_label,
                        a.title, a.details, a.owner_id, a.due_on::text AS due_on, a.status,
                        a.status = 'open' AND a.due_on < (now() AT TIME ZONE 'Africa/Addis_Ababa')::date AS overdue,
                        a.outcome, a.opened_by, a.opened_at, a.closed_by, a.closed_at,
                        (SELECT count(*) FROM cases.corrective_action_cases l WHERE l.action_id = a.id)::int AS cases
                 FROM cases.corrective_actions a
                 JOIN directory.offices o ON o.id = a.office_id
                 JOIN config.root_causes r ON r.code = a.root_cause_code
                 WHERE a.status = 'open' OR NOT ?::boolean
                 ORDER BY a.status <> 'open', CASE WHEN a.status = 'open' THEN a.due_on END, a.closed_at DESC, a.id",
                [$openOnly ? 'true' : 'false'],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'office_id' => $row->office_id,
                'office_name' => $row->office_name,
                'root_cause_code' => $row->root_cause_code,
                'root_cause_label' => $row->root_cause_label,
                'title' => $row->title,
                'details' => $row->details,
                'owner_id' => $row->owner_id,
                'due_on' => $row->due_on,
                'status' => $row->status,
                'overdue' => $row->overdue,
                'outcome' => $row->outcome,
                'opened_by' => $row->opened_by,
                'opened_at' => $row->opened_at,
                'closed_by' => $row->closed_by,
                'closed_at' => $row->closed_at,
                'cases' => $row->cases,
            ], $rows);
        });
    }

    /**
     * The visible cases an action answers, most recently linked first.
     *
     * @return list<array{case_id: string, reference: string, linked_by: string, linked_at: string}>
     */
    public function cases(StaffUser $user, string $actionId): array
    {
        if (! self::isUuid($actionId)) {
            return [];
        }

        return StaffContext::run($user->id, function () use ($actionId): array {
            /** @var list<object{case_id: string, reference: string, linked_by: string, linked_at: string}> $rows */
            $rows = DB::select(
                'SELECT l.case_id, c.reference, l.linked_by, l.linked_at
                 FROM cases.corrective_action_cases l
                 JOIN cases.cases c ON c.id = l.case_id
                 WHERE l.action_id = ?::uuid
                 ORDER BY l.linked_at DESC, c.reference',
                [$actionId],
            );

            return array_map(fn (object $row): array => [
                'case_id' => $row->case_id,
                'reference' => $row->reference,
                'linked_by' => $row->linked_by,
                'linked_at' => $row->linked_at,
            ], $rows);
        });
    }

    /**
     * The actions a case is linked to that the person sees (those of the
     * offices their scope covers), most recently linked first (issue #520).
     *
     * @return list<array{id: string, office_id: string, office_name: string, title: string, owner_id: string, status: string, overdue: bool, linked_by: string, linked_at: string}>
     */
    public function forCase(StaffUser $user, string $caseId): array
    {
        if (! self::isUuid($caseId)) {
            return [];
        }

        return StaffContext::run($user->id, function () use ($caseId): array {
            /** @var list<object{id: string, office_id: string, office_name: string, title: string, owner_id: string, status: string, overdue: bool, linked_by: string, linked_at: string}> $rows */
            $rows = DB::select(
                "SELECT a.id, a.office_id, o.name AS office_name, a.title, a.owner_id, a.status,
                        a.status = 'open' AND a.due_on < (now() AT TIME ZONE 'Africa/Addis_Ababa')::date AS overdue,
                        l.linked_by, l.linked_at
                 FROM cases.corrective_action_cases l
                 JOIN cases.corrective_actions a ON a.id = l.action_id
                 JOIN directory.offices o ON o.id = a.office_id
                 WHERE l.case_id = ?::uuid
                 ORDER BY l.linked_at DESC, a.id",
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'office_id' => $row->office_id,
                'office_name' => $row->office_name,
                'title' => $row->title,
                'owner_id' => $row->owner_id,
                'status' => $row->status,
                'overdue' => $row->overdue,
                'linked_by' => $row->linked_by,
                'linked_at' => $row->linked_at,
            ], $rows);
        });
    }

    /**
     * The active offices whose actions the person manages, id => name, by
     * name: those their scope covers, when they are a supervisor or office
     * head in force (cases.corrective_action_manager); none otherwise.
     *
     * @return array<string, string>
     */
    public function offices(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{id: string, name: string}> $rows */
            $rows = DB::select(
                "SELECT o.id, o.name FROM directory.offices o
                 WHERE o.active AND sla.staff_acts_as(ARRAY['supervisor', 'office_head']) IS NOT NULL AND cases.staff_covers_office(o.id)
                 ORDER BY o.name, o.id",
            );

            return array_column(array_map(fn (object $row): array => (array) $row, $rows), 'name', 'id');
        });
    }

    /**
     * The staff who may own an action of an office, by name, for a
     * supervisor or office head of it (issue #516): those
     * cases.corrective_owner_ok accepts.
     *
     * @return array<string, string> staff id => name
     *
     * @throws CorrectiveActionRefused|CorrectiveActionNotFound
     */
    public function owners(StaffUser $manager, string $officeId): array
    {
        if (! self::isUuid($officeId)) {
            throw new CorrectiveActionNotFound('No office has that id.');
        }

        /** @var list<object{id: string, name: string}> $rows */
        $rows = $this->call($manager, fn (): array => DB::select(
            'SELECT staff_user_id AS id, name FROM cases.corrective_action_owners(?::uuid)',
            [$officeId],
        ), 'No office has that id.');

        return array_column(array_map(fn (object $row): array => (array) $row, $rows), 'name', 'id');
    }

    /**
     * @return string the action's id
     *
     * @throws CorrectiveActionRefused|CorrectiveActionNotFound|InvalidArgumentException
     */
    public function open(StaffUser $manager, string $officeId, string $rootCause, string $title, string $details, string $ownerId, string $dueOn, ?string $sourceIp = null): string
    {
        if (! self::isUuid($officeId)) {
            throw new CorrectiveActionNotFound('No office has that id.');
        }
        if (! self::isUuid($ownerId)) {
            throw new InvalidArgumentException('The owner must be active staff who work for that office.');
        }

        return $this->call($manager, fn (): string => (string) DB::scalar(
            'SELECT cases.open_corrective_action(?::uuid, ?, ?, ?, ?::uuid, ?::date, ?::inet)',
            [$officeId, $rootCause, $title, $details, $ownerId, $dueOn, $sourceIp],
        ), 'No office has that id.');
    }

    /**
     * @throws CorrectiveActionRefused|CorrectiveActionNotFound|InvalidArgumentException
     */
    public function change(StaffUser $manager, string $actionId, ?string $ownerId = null, ?string $dueOn = null, ?string $sourceIp = null): void
    {
        if ($ownerId === null && $dueOn === null) {
            throw new InvalidArgumentException('Give a new owner, a new due date, or both.');
        }
        self::mustBeActionId($actionId);
        if ($ownerId !== null && ! self::isUuid($ownerId)) {
            throw new InvalidArgumentException('The owner must be active staff who work for that office.');
        }

        $this->call($manager, fn (): mixed => DB::select(
            'SELECT cases.change_corrective_action(?::uuid, ?::uuid, ?::date, ?::inet)',
            [$actionId, $ownerId, $dueOn, $sourceIp],
        ));
    }

    /**
     * @throws CorrectiveActionRefused|CorrectiveActionNotFound|CaseNotFound
     */
    public function link(StaffUser $user, string $actionId, string $caseId, ?string $sourceIp = null): void
    {
        self::mustBeActionId($actionId);
        if (! self::isUuid($caseId)) {
            throw new CaseNotFound('No such case.');
        }

        $this->call($user, fn (): mixed => DB::select(
            'SELECT cases.link_corrective_action_case(?::uuid, ?::uuid, ?::inet)',
            [$actionId, $caseId, $sourceIp],
        ));
    }

    /**
     * @throws CorrectiveActionRefused|CorrectiveActionNotFound|InvalidArgumentException
     */
    public function close(StaffUser $manager, string $actionId, string $closedAs, string $outcome, ?string $sourceIp = null): void
    {
        if (! in_array($closedAs, self::CLOSED_AS, true)) {
            throw new InvalidArgumentException('An action closes as done or dropped.');
        }
        self::mustBeActionId($actionId);

        $this->call($manager, fn (): mixed => DB::select(
            'SELECT cases.close_corrective_action(?::uuid, ?, ?, ?::inet)',
            [$actionId, $closedAs, $outcome, $sourceIp],
        ));
    }

    private static function mustBeActionId(string $id): void
    {
        if (! self::isUuid($id)) {
            throw new CorrectiveActionNotFound('No corrective action has that id.');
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
    private function call(StaffUser $user, Closure $callback, string $notFound = 'No corrective action has that id.'): mixed
    {
        try {
            return StaffContext::run($user->id, $callback);
        } catch (QueryException $e) {
            $message = $e->errorInfo[2] ?? '';

            throw match ($e->getCode()) {
                '42501' => new CorrectiveActionRefused('Corrective actions are managed by a supervisor or office head of that office.', previous: $e),
                'P0002' => str_contains($message, 'no such case')
                    ? new CaseNotFound('No such case.', previous: $e)
                    : new CorrectiveActionNotFound($notFound, previous: $e),
                '55000' => new CorrectiveActionRefused(match (true) {
                    str_contains($message, 'closed') => 'This corrective action is closed.',
                    str_contains($message, 'root cause') => 'The case does not have this root cause.',
                    default => 'The case is already linked to this action.',
                }, previous: $e),
                '22023' => new InvalidArgumentException(match (true) {
                    str_contains($message, 'root cause') => 'Choose an active root cause from the list.',
                    str_contains($message, 'owner') => 'The owner must be active staff who work for that office.',
                    str_contains($message, 'past') => 'The due date cannot be in the past.',
                    default => 'Give a new owner or a new due date.',
                }, previous: $e),
                '23514', '23502', '22007', '22008' => new InvalidArgumentException(
                    'An action needs a title of 5 to 200 characters, details of 10 to 2000, and a valid due date; '
                    .'an outcome needs 10 to 2000 characters.',
                    previous: $e,
                ),
                default => $e,
            };
        }
    }
}
