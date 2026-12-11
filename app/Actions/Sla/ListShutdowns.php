<?php

namespace App\Actions\Sla;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The shutdowns on the D05 page (issue #248; sla-escalation.md §7): the
 * open one first, then the rest by start, newest first. Every staff
 * member may read them; they hold no case data.
 */
final class ListShutdowns
{
    public const MAX_ROWS = 200;

    /**
     * @return list<array{id: string, kind: string, started_at: string, backdated: bool, reason: string, public_note_key: string, declared_by: string, declared_by_name: string, declared_at: string, open: bool, ended_at: ?string, ended_by: ?string, ended_by_name: ?string, end_recorded_at: ?string, end_reason: ?string}>
     *
     * @throws InvalidArgumentException
     */
    public function handle(StaffUser $user, int $limit = 50): array
    {
        if ($limit < 1 || $limit > self::MAX_ROWS) {
            throw new InvalidArgumentException('List 1 to '.self::MAX_ROWS.' shutdowns.');
        }

        /** @var list<object{id: string, kind: string, started_at: string, backdated: bool, reason: string, public_note_key: string, declared_by: string, declared_by_name: string, declared_at: string, ended_at: ?string, ended_by: ?string, ended_by_name: ?string, end_recorded_at: ?string, end_reason: ?string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT s.id, s.kind, s.started_at, s.backdated, s.reason, s.public_note_key,
                    s.declared_by, d.name AS declared_by_name, s.declared_at,
                    s.ended_at, s.ended_by, e.name AS ended_by_name, s.end_recorded_at, s.end_reason
             FROM sla.shutdown_declarations s
             JOIN access.staff_users d ON d.id = s.declared_by
             LEFT JOIN access.staff_users e ON e.id = s.ended_by
             ORDER BY (s.ended_at IS NULL) DESC, s.started_at DESC, s.id DESC
             LIMIT ?',
            [$limit],
        ));

        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'id' => $row->id,
                'kind' => $row->kind,
                'started_at' => $row->started_at,
                'backdated' => $row->backdated,
                'reason' => $row->reason,
                'public_note_key' => $row->public_note_key,
                'declared_by' => $row->declared_by,
                'declared_by_name' => $row->declared_by_name,
                'declared_at' => $row->declared_at,
                'open' => $row->ended_at === null,
                'ended_at' => $row->ended_at,
                'ended_by' => $row->ended_by,
                'ended_by_name' => $row->ended_by_name,
                'end_recorded_at' => $row->end_recorded_at,
                'end_reason' => $row->end_reason,
            ];
        }

        return $list;
    }
}
