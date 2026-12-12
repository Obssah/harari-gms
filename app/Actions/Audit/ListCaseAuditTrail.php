<?php

namespace App\Actions\Audit;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The case workspace's audit trail tab (screen C05g; issue #394; FM-094;
 * Q156): the case's events, newest first, a page of at most 200 at a
 * time, for whoever can see the case. The next page passes the last id it
 * got as $before. Who acted, what and when; the details and source
 * addresses stay on the auditor's page (C20).
 */
final class ListCaseAuditTrail
{
    public const MAX_PAGE = 200;

    /**
     * @return list<array{id: int, occurred_at: string, actor_kind: string, actor_ref: ?string, actor_name: ?string, actor_role: ?string, action: string}>
     *
     * @throws CaseNotFound|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, ?int $before = null, int $limit = 50): array
    {
        try {
            /** @var list<object{id: int, occurred_at: string, actor_kind: string, actor_ref: ?string, actor_name: ?string, actor_role: ?string, action: string}> $rows */
            $rows = StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT id, occurred_at, actor_kind, actor_ref, actor_name, actor_role, action
                 FROM audit.case_trail(?::uuid, ?::bigint, ?::integer)',
                [$caseId, $before, $limit],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'P0002' => new CaseNotFound('No such case.', previous: $e),
                '22023' => new InvalidArgumentException('A page holds 1 to '.self::MAX_PAGE.' events.', previous: $e),
                default => $e,
            };
        }

        return array_map(fn (object $row): array => [
            'id' => $row->id,
            'occurred_at' => $row->occurred_at,
            'actor_kind' => $row->actor_kind,
            'actor_ref' => $row->actor_ref,
            'actor_name' => $row->actor_name,
            'actor_role' => $row->actor_role,
            'action' => $row->action,
        ], $rows);
    }
}
