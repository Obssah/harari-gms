<?php

namespace App\Actions\Audit;

use App\Domain\Audit\AuditLogRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The audit log page (C20; issue #240; Q88): an auditor or the DPO finds
 * events by who acted, the case, the action (exactly, or a prefix such as
 * "case") and a time range, newest first, a page of at most 200 at a time.
 * The next page passes the last id it got as $before. The table's own
 * policy decides which events show: a case's events only while the
 * person sees the case, so nobody is above the exclusion set.
 */
final class SearchAuditLog
{
    public const MAX_PAGE = 200;

    /** Times go to the database to the microsecond, as the events hold them. */
    public const TIME_FORMAT = 'Y-m-d\\TH:i:s.uP';

    /**
     * @return list<array{id: int, occurred_at: string, actor_kind: string, actor_ref: ?string, actor_role: ?string, action: string, case_id: ?string, subject: ?string, data: array<string, mixed>, source_ip: ?string}>
     *
     * @throws AuditLogRefused|InvalidArgumentException
     */
    public function handle(
        StaffUser $user,
        ?string $actorId = null,
        ?string $caseId = null,
        ?string $action = null,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null,
        ?int $before = null,
        int $limit = 50,
    ): array {
        try {
            /** @var list<object{id: int, occurred_at: string, actor_kind: string, actor_ref: ?string, actor_role: ?string, action: string, case_id: ?string, subject: ?string, data: string, source_ip: ?string}> $rows */
            $rows = StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT id, occurred_at, actor_kind, actor_ref, actor_role, action, case_id, subject, data, source_ip
                 FROM audit.search_events(?::uuid, ?::uuid, ?, ?::timestamptz, ?::timestamptz, ?::bigint, ?::integer)',
                [$actorId, $caseId, $action, $from?->format(self::TIME_FORMAT), $to?->format(self::TIME_FORMAT), $before, $limit],
            ));
        } catch (QueryException $e) {
            throw AuditLogErrors::map($e);
        }

        return array_map(fn (object $row): array => AuditLogRow::from($row), $rows);
    }
}
