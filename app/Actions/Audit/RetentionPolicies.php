<?php

namespace App\Actions\Audit;

use App\Domain\Audit\RetentionChangeRefused;
use App\Domain\Audit\RetentionClassNotFound;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The retention policies behind screen D10 (issue #295; data-model.md §9;
 * DPIA §5; Q108): how long each retention class keeps a closed case before
 * it becomes a tombstone. The DPO changes a period with a reason and a
 * fresh step-up; a shorter period applies in full only 30 days later.
 * ⚠ The periods themselves need legal confirmation (Q11, LQ-16).
 */
final class RetentionPolicies
{
    public const STEP_UP_ACTION = 'retention.policy_change';

    /**
     * Every retention class, the default first: its period, the period in
     * force now (longer while a shorter one waits out its 30 days), and the
     * last change.
     *
     * @return list<array{retention_class: string, keep_for: string, in_force: string, then_do: string, is_default: bool, full_effect_at: ?string, changed_at: ?string, changed_by_name: ?string, change_reason: ?string}>
     */
    public function list(StaffUser $user): array
    {
        /** @var list<object{retention_class: string, keep_for: string, in_force: string, then_do: string, is_default: bool, full_effect_at: ?string, changed_at: ?string, changed_by_name: ?string, change_reason: ?string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "SELECT p.retention_class, p.keep_for::text AS keep_for, config.effective_keep_for(p)::text AS in_force, p.then_do, p.is_default,
                    CASE WHEN config.effective_keep_for(p) <> p.keep_for
                         THEN to_char((p.changed_at + interval '30 days') AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') END AS full_effect_at,
                    to_char(p.changed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS changed_at,
                    s.name AS changed_by_name, p.change_reason
               FROM config.retention_policies p
               LEFT JOIN access.staff_users s ON s.id = p.changed_by
              ORDER BY p.is_default DESC, p.retention_class",
        ));

        return array_map(fn (object $r): array => [
            'retention_class' => $r->retention_class, 'keep_for' => $r->keep_for, 'in_force' => $r->in_force,
            'then_do' => $r->then_do, 'is_default' => $r->is_default, 'full_effect_at' => $r->full_effect_at,
            'changed_at' => $r->changed_at, 'changed_by_name' => $r->changed_by_name, 'change_reason' => $r->change_reason,
        ], $rows);
    }

    /**
     * Sets a class's period to $years years and $months months (1 to 30
     * years in all), as the DPO, spending a fresh step-up.
     *
     * @throws RetentionChangeRefused|RetentionClassNotFound|StepUpRequired|InvalidArgumentException
     */
    public function change(StaffUser $dpo, string $retentionClass, int $years, int $months, string $reason, ?string $sourceIp = null): void
    {
        if ($years < 0 || $months < 0 || $months > 11) {
            throw new InvalidArgumentException('A period is whole years and 0 to 11 months.');
        }

        try {
            StaffContext::run($dpo->id, fn (): array => DB::select(
                'SELECT config.change_retention_period(?, make_interval(years => ?, months => ?), ?, ?::inet)',
                [$retentionClass, $years, $months, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            $message = (string) ($e->errorInfo[2] ?? $e->getMessage());
            throw match ($e->getCode()) {
                '42501' => str_contains($message, 'step-up required')
                    ? new StepUpRequired(self::STEP_UP_ACTION, null)
                    : new RetentionChangeRefused('Only the DPO changes a retention period.', previous: $e),
                'P0002' => new RetentionClassNotFound('No retention class has that name.', previous: $e),
                '22023' => new InvalidArgumentException(str_contains($message, 'already')
                    ? 'The class already keeps cases for that period.'
                    : 'A retention period is 1 to 30 years.', previous: $e),
                '23514', '23502' => new InvalidArgumentException('A change needs a reason of 10 to 2000 characters.', previous: $e),
                default => $e,
            };
        }
    }
}
