<?php

namespace App\Actions\Cases;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The deadline of each case on one page of a queue (screen C03; issue
 * #1207), over sla.queue_deadlines: the soonest due time of its running
 * staff clocks, whether one is paused, and the worst health. Read in the
 * person's RLS context; a case they may not see, or with no running staff
 * clock, has no entry.
 */
final class ListQueueDeadlines
{
    /** sla.queue_deadlines takes at most this many cases a call. */
    public const MAX = 500;

    /**
     * @param  list<string>  $caseIds
     * @return array<string, array{due_at: string, paused: bool, health: string}> case id => its deadline
     */
    public function handle(StaffUser $user, array $caseIds): array
    {
        $caseIds = array_slice(array_values(array_unique(array_filter($caseIds, fn (string $id): bool => preg_match('/^[0-9a-f-]{36}$/', $id) === 1))), 0, self::MAX);
        if ($caseIds === []) {
            return [];
        }

        /** @var list<object{case_id: string, due_at: string, paused: bool, health: string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT case_id::text AS case_id, due_at::text AS due_at, paused, health FROM sla.queue_deadlines(?::uuid[])',
            ['{'.implode(',', $caseIds).'}'],
        ));

        $deadlines = [];
        foreach ($rows as $row) {
            $deadlines[$row->case_id] = ['due_at' => $row->due_at, 'paused' => $row->paused, 'health' => $row->health];
        }

        return $deadlines;
    }
}
