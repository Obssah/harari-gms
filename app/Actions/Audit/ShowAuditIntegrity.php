<?php

namespace App\Actions\Audit;

use App\Domain\Audit\AuditLogRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * The audit integrity page (D17; issue #244; Q90), for an auditor or the
 * DPO in force: the chain's last event, the last check (who ran it, when,
 * and what it found), the last anchor and the events since it, and the
 * year the partitions reach.
 */
final class ShowAuditIntegrity
{
    /**
     * @return array{last_event_id: int, last_check: ?array{id: int, checked_at: string, checked_by: ?string, up_to_event_id: int, sound: bool, problem: ?string, first_bad_id: ?int, anchor_problems: list<string>}, last_anchor: ?array{id: int, up_to_event_id: int, anchored_at: string}, events_since_anchor: int, partitioned_through: int}
     *
     * @throws AuditLogRefused|JsonException
     */
    public function handle(StaffUser $user): array
    {
        try {
            /** @var list<object{last_event_id: int, check_id: ?int, checked_at: ?string, checked_by: ?string, check_up_to: ?int, sound: ?bool, problem: ?string, first_bad_id: ?int, anchor_problems: ?string, anchor_id: ?int, anchored_up_to: ?int, anchored_at: ?string, events_since_anchor: int, partitioned_through: int}> $rows */
            $rows = StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT last_event_id, check_id, checked_at, checked_by, check_up_to, sound, problem, first_bad_id,
                        to_jsonb(anchor_problems)::text AS anchor_problems, anchor_id, anchored_up_to, anchored_at,
                        events_since_anchor, partitioned_through
                 FROM audit.integrity_status()',
            ));
        } catch (QueryException $e) {
            throw $e->getCode() === '42501'
                ? new AuditLogRefused('Only an auditor or the DPO reads the audit chain status.', previous: $e)
                : $e;
        }
        $row = $rows[0];

        $lastCheck = null;
        if ($row->check_id !== null && $row->checked_at !== null && $row->check_up_to !== null && $row->sound !== null && $row->anchor_problems !== null) {
            $problems = json_decode($row->anchor_problems, true, 512, JSON_THROW_ON_ERROR);
            $lastCheck = [
                'id' => $row->check_id,
                'checked_at' => $row->checked_at,
                'checked_by' => $row->checked_by,
                'up_to_event_id' => $row->check_up_to,
                'sound' => $row->sound,
                'problem' => $row->problem,
                'first_bad_id' => $row->first_bad_id,
                'anchor_problems' => is_array($problems) ? array_values(array_map(strval(...), $problems)) : [],
            ];
        }

        $lastAnchor = null;
        if ($row->anchor_id !== null && $row->anchored_up_to !== null && $row->anchored_at !== null) {
            $lastAnchor = ['id' => $row->anchor_id, 'up_to_event_id' => $row->anchored_up_to, 'anchored_at' => $row->anchored_at];
        }

        return [
            'last_event_id' => $row->last_event_id,
            'last_check' => $lastCheck,
            'last_anchor' => $lastAnchor,
            'events_since_anchor' => $row->events_since_anchor,
            'partitioned_through' => $row->partitioned_through,
        ];
    }
}
