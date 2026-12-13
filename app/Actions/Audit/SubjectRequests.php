<?php

namespace App\Actions\Audit;

use App\Domain\Audit\SubjectRequestNotFound;
use App\Domain\Audit\SubjectRequestRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Closure;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The register of data-subject requests on screen C21, the DPO queue
 * (issue #319; FM-068; DPIA §7; LEG-13; Q120). The DPO records each
 * request, extends it once if needed, and closes it with an outcome.
 * A request is due 30 days after the Addis Ababa date it was received
 * (⚠ working value, LQ-01). Auditors and the DPO read the register.
 */
final class SubjectRequests
{
    public const CHANNELS = ['site', 'in_person', 'letter', 'email', 'phone'];

    public const REQUESTERS = ['case_filer', 'staff_member', 'reported_official', 'other'];

    public const RIGHTS = ['information', 'access', 'rectification', 'erasure', 'restriction', 'objection', 'portability'];

    public const OUTCOMES = ['fulfilled', 'partly_fulfilled', 'refused', 'withdrawn'];

    /**
     * Every request, open ones first, soonest due first, then the most
     * recently closed: with its effective due date and whether it is (or
     * was) answered late, by the Addis Ababa date.
     * recorded_by_name is null for a request the filer made on the citizen
     * site (A27b; issue #325).
     *
     * @return list<array{id: string, received_at: string, channel: string, requester_kind: string, case_id: ?string, case_reference: ?string, staff_user_id: ?string, staff_name: ?string, rights: list<string>, summary: string, due_on: string, extended_to: ?string, extension_reason: ?string, late: bool, recorded_by_name: ?string, outcome: ?string, outcome_note: ?string, closed_at: ?string}>
     */
    public function list(StaffUser $user): array
    {
        /** @var list<object{id: string, received_at: string, channel: string, requester_kind: string, case_id: ?string, case_reference: ?string, staff_user_id: ?string, staff_name: ?string, rights: string, summary: string, due_on: string, extended_to: ?string, extension_reason: ?string, late: bool, recorded_by_name: ?string, outcome: ?string, outcome_note: ?string, closed_at: ?string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "SELECT q.id, q.received_at, q.channel, q.requester_kind, q.case_id, audit.subject_request_case_reference(q.case_id) AS case_reference,
                    q.staff_user_id, u.name AS staff_name, array_to_json(q.rights)::text AS rights, q.summary,
                    q.due_on::text AS due_on, q.extended_to::text AS extended_to, q.extension_reason,
                    (coalesce(q.closed_at, clock_timestamp()) AT TIME ZONE 'Africa/Addis_Ababa')::date > coalesce(q.extended_to, q.due_on) AS late,
                    r.name AS recorded_by_name, q.outcome, q.outcome_note, q.closed_at
               FROM audit.data_subject_requests q
               LEFT JOIN access.staff_users r ON r.id = q.recorded_by
               LEFT JOIN access.staff_users u ON u.id = q.staff_user_id
              ORDER BY q.closed_at IS NOT NULL, CASE WHEN q.closed_at IS NULL THEN coalesce(q.extended_to, q.due_on) END, q.closed_at DESC, q.id",
        ));

        return array_map(function (object $r): array {
            /** @var list<string> $rights */
            $rights = json_decode($r->rights, true, flags: JSON_THROW_ON_ERROR);

            return [
                'id' => $r->id, 'received_at' => $r->received_at, 'channel' => $r->channel, 'requester_kind' => $r->requester_kind,
                'case_id' => $r->case_id, 'case_reference' => $r->case_reference,
                'staff_user_id' => $r->staff_user_id, 'staff_name' => $r->staff_name,
                'rights' => $rights, 'summary' => $r->summary, 'due_on' => $r->due_on,
                'extended_to' => $r->extended_to, 'extension_reason' => $r->extension_reason, 'late' => $r->late,
                'recorded_by_name' => $r->recorded_by_name,
                'outcome' => $r->outcome, 'outcome_note' => $r->outcome_note, 'closed_at' => $r->closed_at,
            ];
        }, $rows);
    }

    /**
     * The id of the case with $reference (any letter case), for the DPO
     * recording a request about it; null if there is none (Q171).
     *
     * @throws SubjectRequestRefused
     */
    public function caseByReference(StaffUser $dpo, string $reference): ?string
    {
        $id = $this->call($dpo, fn (): mixed => DB::scalar('SELECT audit.subject_request_case_id(?)', [$reference]));

        return is_string($id) ? $id : null;
    }

    /**
     * Records a request received at $receivedAt. Returns its id.
     *
     * @param  list<string>  $rights  some of RIGHTS
     *
     * @throws SubjectRequestRefused|SubjectRequestNotFound|InvalidArgumentException
     */
    public function record(
        StaffUser $dpo, DateTimeInterface $receivedAt, string $channel, string $requesterKind, ?string $caseId, ?string $staffId,
        array $rights, string $summary, ?string $sourceIp = null,
    ): string {
        if (! in_array($channel, self::CHANNELS, true) || ! in_array($requesterKind, self::REQUESTERS, true)
            || $rights === [] || array_diff($rights, self::RIGHTS) !== []) {
            throw new InvalidArgumentException('Name a known channel, a known kind of requester and one or more known rights.');
        }
        if ($caseId !== null && ! self::isUuid($caseId)) {
            throw new SubjectRequestNotFound('No case has that id.');
        }
        if ($staffId !== null && ! self::isUuid($staffId)) {
            throw new SubjectRequestNotFound('No staff member has that id.');
        }

        return (string) $this->call($dpo, fn (): mixed => DB::scalar(
            'SELECT audit.record_subject_request(?::timestamptz, ?, ?, ?::uuid, ?::uuid, ?::text[], ?, ?::inet)',
            [$receivedAt->format(DATE_ATOM), $channel, $requesterKind, $caseId, $staffId, '{'.implode(',', $rights).'}', $summary, $sourceIp],
        ));
    }

    /**
     * Extends an open request once, to $to (a local date at most 30 days after it was due), with a reason.
     *
     * @throws SubjectRequestRefused|SubjectRequestNotFound|InvalidArgumentException
     */
    public function extend(StaffUser $dpo, string $requestId, DateTimeInterface $to, string $reason, ?string $sourceIp = null): void
    {
        $this->call($dpo, fn (): mixed => DB::select(
            'SELECT audit.extend_subject_request(?::uuid, ?::date, ?, ?::inet)',
            [$requestId, $to->format('Y-m-d'), $reason, $sourceIp],
        ));
    }

    /**
     * Closes an open request with its outcome and a note.
     *
     * @throws SubjectRequestRefused|SubjectRequestNotFound|InvalidArgumentException
     */
    public function close(StaffUser $dpo, string $requestId, string $outcome, string $note, ?string $sourceIp = null): void
    {
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw new InvalidArgumentException('Name a known outcome: fulfilled, partly fulfilled, refused or withdrawn.');
        }

        $this->call($dpo, fn (): mixed => DB::select(
            'SELECT audit.close_subject_request(?::uuid, ?, ?, ?::inet)',
            [$requestId, $outcome, $note, $sourceIp],
        ));
    }

    private static function isUuid(string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1;
    }

    /**
     * @param  Closure(): mixed  $callback
     */
    private function call(StaffUser $dpo, Closure $callback): mixed
    {
        try {
            return StaffContext::run($dpo->id, $callback);
        } catch (QueryException $e) {
            $message = (string) ($e->errorInfo[2] ?? $e->getMessage());
            throw match ($e->getCode()) {
                '42501' => new SubjectRequestRefused('Only the DPO keeps the register of data-subject requests.', previous: $e),
                '55000' => new SubjectRequestRefused(match (true) {
                    str_contains($message, 'legal hold') => 'A legal hold covers the case, so a request to erase it cannot be fulfilled.',
                    str_contains($message, 'already extended') => 'This request has already been extended once.',
                    default => 'This request is closed.',
                }, previous: $e),
                'P0002', '22P02' => new SubjectRequestNotFound(match (true) {
                    str_contains($message, 'no such case') => 'No case has that id.',
                    str_contains($message, 'no such staff member') => 'No staff member has that id.',
                    default => 'No data-subject request has that id.',
                }, previous: $e),
                '22023' => new InvalidArgumentException('A request cannot be received in the future.', previous: $e),
                '23514', '23502' => new InvalidArgumentException(
                    'The request is incomplete or inconsistent: a summary, reason or note of 10 to 2000 characters; '
                    .'a case for a case filer and a staff account for a staff member, and nothing else; '
                    .'and an extension to a date after the due date and at most 30 days later.', previous: $e),
                default => $e,
            };
        }
    }
}
