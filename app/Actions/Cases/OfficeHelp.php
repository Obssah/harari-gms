<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\HelpRequestNotFound;
use App\Domain\Cases\HelpRequestRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Help from another office (FM-042; issue #344; Q132). The lead office
 * asks another office one question about a case it is working on, due on
 * a day. Staff who handle cases in that office answer it, and a
 * supervisor or office head there may decline it with a reason; whoever
 * asked, a supervisor or an office head withdraws it with a reason. The
 * office asked never sees the case: its inbox holds the question, the
 * office that asked and the due day. The rules are in the
 * cases.*_help_request functions and cases.ask_office_help.
 */
final class OfficeHelp
{
    /**
     * The requests on a case the person sees: open ones first, soonest
     * due, then closed ones, most recently closed first.
     *
     * @return list<array{id: string, to_office_id: string, to_office_name: string, question: ?string, due_on: string, overdue: bool, status: string, reply: ?string, asked_by: string, asked_at: string, closed_by: ?string, closed_at: ?string}>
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

            /** @var list<object{id: string, to_office_id: string, to_office_name: string, question: ?string, due_on: string, overdue: bool, status: string, reply: ?string, asked_by: string, asked_at: string, closed_by: ?string, closed_at: ?string}> $rows */
            $rows = DB::select(
                "SELECT h.id, h.to_office_id, o.name AS to_office_name, h.question, h.due_on::text AS due_on,
                        h.status = 'open' AND h.due_on < (now() AT TIME ZONE 'Africa/Addis_Ababa')::date AS overdue,
                        h.status, h.reply, h.asked_by, h.asked_at, h.closed_by, h.closed_at
                 FROM cases.help_requests h
                 JOIN directory.offices o ON o.id = h.to_office_id
                 WHERE h.case_id = ?::uuid
                 ORDER BY CASE WHEN h.status = 'open' THEN h.due_on END, h.closed_at DESC, h.asked_at, h.id",
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'to_office_id' => $row->to_office_id,
                'to_office_name' => $row->to_office_name,
                'question' => $row->question,
                'due_on' => $row->due_on,
                'overdue' => $row->overdue,
                'status' => $row->status,
                'reply' => $row->reply,
                'asked_by' => $row->asked_by,
                'asked_at' => $row->asked_at,
                'closed_by' => $row->closed_by,
                'closed_at' => $row->closed_at,
            ], $rows);
        });
    }

    /**
     * The requests to the offices the person handles cases in: open ones
     * first, soonest due, then closed ones, most recently closed first.
     * Never the case itself.
     *
     * @return list<array{id: string, from_office_id: string, from_office_name: string, to_office_id: string, to_office_name: string, question: ?string, due_on: string, overdue: bool, asked_at: string, status: string, reply: ?string, closed_at: ?string}>
     */
    public function inbox(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{id: string, from_office_id: string, from_office_name: string, to_office_id: string, to_office_name: string, question: ?string, due_on: string, overdue: bool, asked_at: string, status: string, reply: ?string, closed_at: ?string}> $rows */
            $rows = DB::select(
                "SELECT id, from_office_id, from_office_name, to_office_id, to_office_name, question, due_on::text AS due_on,
                        status = 'open' AND due_on < (now() AT TIME ZONE 'Africa/Addis_Ababa')::date AS overdue,
                        asked_at, status, reply, closed_at
                 FROM cases.help_inbox()",
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'from_office_id' => $row->from_office_id,
                'from_office_name' => $row->from_office_name,
                'to_office_id' => $row->to_office_id,
                'to_office_name' => $row->to_office_name,
                'question' => $row->question,
                'due_on' => $row->due_on,
                'overdue' => $row->overdue,
                'asked_at' => $row->asked_at,
                'status' => $row->status,
                'reply' => $row->reply,
                'closed_at' => $row->closed_at,
            ], $rows);
        });
    }

    /**
     * @param  string  $dueOn  Y-m-d, an Addis Ababa day, today or later
     * @return string the request's id
     *
     * @throws CaseNotFound|HelpRequestRefused|InvalidArgumentException
     */
    public function ask(StaffUser $user, string $caseId, string $officeId, string $question, string $dueOn, ?string $sourceIp = null): string
    {
        if (! self::isUuid($caseId)) {
            throw new CaseNotFound('No such case.');
        }
        if (! self::isUuid($officeId)) {
            throw new InvalidArgumentException('Help is asked of another active office.');
        }

        return $this->call($user, fn (): string => (string) DB::scalar(
            'SELECT cases.ask_office_help(?::uuid, ?::uuid, ?, ?::date, ?::inet)',
            [$caseId, $officeId, $question, $dueOn, $sourceIp],
        ));
    }

    /**
     * @throws HelpRequestNotFound|HelpRequestRefused|InvalidArgumentException
     */
    public function answer(StaffUser $user, string $requestId, string $answer, ?string $sourceIp = null): void
    {
        $this->close($user, 'answer', $requestId, $answer, $sourceIp);
    }

    /**
     * @throws HelpRequestNotFound|HelpRequestRefused|InvalidArgumentException
     */
    public function decline(StaffUser $user, string $requestId, string $reason, ?string $sourceIp = null): void
    {
        $this->close($user, 'decline', $requestId, $reason, $sourceIp);
    }

    /**
     * @throws HelpRequestNotFound|HelpRequestRefused|InvalidArgumentException
     */
    public function withdraw(StaffUser $user, string $requestId, string $reason, ?string $sourceIp = null): void
    {
        $this->close($user, 'withdraw', $requestId, $reason, $sourceIp);
    }

    /**
     * @param  'answer'|'decline'|'withdraw'  $how
     */
    private function close(StaffUser $user, string $how, string $requestId, string $text, ?string $sourceIp): void
    {
        if (! self::isUuid($requestId)) {
            throw new HelpRequestNotFound('No help request has that id.');
        }

        $this->call($user, fn (): mixed => DB::select(
            "SELECT cases.{$how}_help_request(?::uuid, ?, ?::inet)", [$requestId, $text, $sourceIp],
        ));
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
                    : new HelpRequestNotFound('No help request has that id.', previous: $e),
                '42501' => new HelpRequestRefused(match (true) {
                    str_contains($message, 'declines') => 'A supervisor or office head of the office asked declines a request.',
                    str_contains($message, 'withdraws') => 'Whoever asked, a supervisor or an office head withdraws a request.',
                    default => 'Only the staff who handle cases ask another office for help.',
                }, previous: $e),
                '55000' => new HelpRequestRefused(match (true) {
                    str_contains($message, 'already answered') => 'The request is already answered, declined or withdrawn.',
                    str_contains($message, 'senior-official') => 'A senior-official case stays with the independent queue.',
                    str_contains($message, 'already has') => 'That office already has an open request on this case.',
                    default => 'Help is asked while the case is being worked on.',
                }, previous: $e),
                '22023', '22007', '22008' => new InvalidArgumentException(match (true) {
                    str_contains($message, 'another active office') => 'Help is asked of another active office.',
                    str_contains($message, 'question has') => 'A question has 10 to 2000 characters.',
                    str_contains($message, 'answer has') => 'An answer has 3 to 2000 characters.',
                    str_contains($message, 'reason') => 'A declined or withdrawn request gives a reason of 3 to 2000 characters.',
                    default => 'An answer is due today or later, on a valid date.',
                }, previous: $e),
                default => $e,
            };
        }
    }
}
