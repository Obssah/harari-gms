<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseQueue;
use App\Domain\Cases\QueueNotAllowed;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The "My work" page of the staff console (screen C02; issue #303; Q112):
 * the signed-in person's running deadlines, the interim replies due, a
 * count for each queue tab they may open (C03) and the cases escalated to
 * them. It runs in the staff RLS context, like the queue tabs, so a case
 * the person cannot see, or is excluded from, never appears.
 */
final class ShowMyWork
{
    public function __construct(private readonly ListQueue $queues) {}

    /**
     * @param  DateTimeInterface|null  $today  the local date for hold review dates; today in Addis Ababa by default
     * @return array{
     *     clocks: list<array{case_id: string, reference: string, state: string, clock: string, due_at: string, used_pct: float, health: string, interim_reply_due: bool}>,
     *     interim_replies_due: list<array{case_id: string, reference: string, state: string, clock: string, due_at: string, used_pct: float, health: string, interim_reply_due: bool}>,
     *     queues: array<string, int>,
     *     escalations: list<array{id: string, reference: string, state: string, lead_office_id: ?string, lead_office_name: ?string, escalation_level: int, since: string}>,
     * }
     *
     * @throws QueueNotAllowed
     */
    public function handle(StaffUser $user, ?DateTimeInterface $today = null): array
    {
        try {
            $clocks = StaffContext::run($user->id, function (): array {
                /** @var list<object{case_id: string, reference: string, state: string, clock_kind: string, due_at: string, used_pct: string, health: string, interim_reply_due: bool}> $rows */
                $rows = DB::select('SELECT * FROM cases.my_work_clocks()');

                return array_map(fn (object $row): array => [
                    'case_id' => $row->case_id,
                    'reference' => $row->reference,
                    'state' => $row->state,
                    'clock' => $row->clock_kind,
                    'due_at' => $row->due_at,
                    'used_pct' => (float) $row->used_pct,
                    'health' => $row->health,
                    'interim_reply_due' => $row->interim_reply_due,
                ], $rows);
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '42501') {
                throw new QueueNotAllowed('My work is not for this person.', previous: $e);
            }
            throw $e;
        }

        $queues = [];
        $escalations = [];
        foreach (CaseQueue::cases() as $queue) {
            try {
                $rows = $this->queues->handle($user, $queue, $today);
            } catch (QueueNotAllowed) {
                continue;
            }
            $queues[$queue->value] = count($rows);
            if ($queue === CaseQueue::EscalatedToMe) {
                $escalations = $rows;
            }
        }

        return [
            'clocks' => $clocks,
            'interim_replies_due' => array_values(array_filter($clocks, fn (array $clock): bool => $clock['interim_reply_due'])),
            'queues' => $queues,
            'escalations' => $escalations,
        ];
    }
}
