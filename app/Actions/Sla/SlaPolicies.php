<?php

namespace App\Actions\Sla;

use App\Domain\Sla\SlaPolicyRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * The SLA policies behind screens D05 and D06 (issue #285;
 * sla-escalation.md §2, §5; Q105, Q107). Each policy (a category, or the
 * region default, × standard or urgent) has numbered versions that never
 * change; the newest is in force for cases registered from then on.
 * Any staff member may read them: they hold no case data. Publishing a
 * version is for an administrator, with a reason and a fresh step-up,
 * over sla.publish_policy_version, which writes sla.policy_published.
 */
final class SlaPolicies
{
    public const STEP_UP_ACTION = 'sla.policy_publish';

    /** The numbers of a version, in the order the pages show them. */
    public const NUMBERS = [
        'ack_paper_working_days', 'first_response_working_days', 'resolution_days', 'extension_max_days',
        'extension_max_count', 'at_risk_pct', 'half_time_pct', 'late_days', 'hold_overdue_working_days',
        'no_action_working_days', 'transfer_cap', 'no_reply_days_with_channel', 'no_reply_days_without_channel',
        'appeal_days', 'rating_window_days', 'reopen_days',
    ];

    private const VERSION = "v.id AS version_id, v.version, s.name AS published_by_name, v.created_at AS published_at, v.reason,
        (to_jsonb(v) - 'id' - 'policy_id' - 'version' - 'created_by' - 'created_at' - 'reason' - 'step_up_id')::text AS numbers";

    /**
     * Every policy with its version in force: the region default first,
     * then by category key, standard before urgent.
     *
     * @return list<array{policy_id: string, category_id: ?string, category_key: ?string, priority: string, version_id: string, version: int, numbers: array<string, int>, published_by_name: ?string, published_at: string, reason: ?string}>
     *
     * @throws JsonException
     */
    public function list(StaffUser $user): array
    {
        /** @var list<object{policy_id: string, category_id: ?string, category_key: ?string, priority: string, version_id: string, version: int, numbers: string, published_by_name: ?string, published_at: string, reason: ?string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT p.id AS policy_id, p.category_id, c.key AS category_key, p.priority, '.self::VERSION.'
             FROM sla.sla_policies p
             JOIN LATERAL (SELECT * FROM sla.sla_policy_versions x WHERE x.policy_id = p.id ORDER BY x.version DESC LIMIT 1) v ON true
             LEFT JOIN config.categories c ON c.id = p.category_id
             LEFT JOIN access.staff_users s ON s.id = v.created_by
             ORDER BY p.category_id IS NOT NULL, c.key, p.priority',
        ));

        return array_map(fn (object $r): array => [
            'policy_id' => $r->policy_id, 'category_id' => $r->category_id, 'category_key' => $r->category_key, 'priority' => $r->priority,
            ...self::version($r),
        ], $rows);
    }

    /**
     * A policy's versions, newest first; empty for an unknown policy.
     *
     * @return list<array{version_id: string, version: int, numbers: array<string, int>, published_by_name: ?string, published_at: string, reason: ?string}>
     *
     * @throws JsonException
     */
    public function versions(StaffUser $user, string $policyId): array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $policyId) !== 1) {
            return [];
        }

        /** @var list<object{version_id: string, version: int, numbers: string, published_by_name: ?string, published_at: string, reason: ?string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT '.self::VERSION.'
             FROM sla.sla_policy_versions v LEFT JOIN access.staff_users s ON s.id = v.created_by
             WHERE v.policy_id = ? ORDER BY v.version DESC',
            [$policyId],
        ));

        return array_map(self::version(...), $rows);
    }

    /**
     * Publishes a new version of the policy for $categoryId (null for the
     * region default) and $priority. Numbers not given are copied from
     * the version in force.
     *
     * @param  array<string, int>  $numbers
     * @return string the new version's id
     *
     * @throws SlaPolicyRefused|StepUpRequired|InvalidArgumentException|JsonException
     */
    public function publish(StaffUser $administrator, ?string $categoryId, string $priority, array $numbers, string $reason, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($administrator->id, fn (): string => (string) DB::scalar(
                'SELECT sla.publish_policy_version(?::uuid, ?, ?::jsonb, ?, ?::inet)',
                [$categoryId, $priority, json_encode((object) $numbers, JSON_THROW_ON_ERROR), $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw self::refusal($e);
        }
    }

    /**
     * @param  object{version_id: string, version: int, numbers: string, published_by_name: ?string, published_at: string, reason: ?string}  $r
     * @return array{version_id: string, version: int, numbers: array<string, int>, published_by_name: ?string, published_at: string, reason: ?string}
     *
     * @throws JsonException
     */
    private static function version(object $r): array
    {
        $all = json_decode($r->numbers, true, 512, JSON_THROW_ON_ERROR);
        $numbers = [];
        foreach (self::NUMBERS as $key) {
            $numbers[$key] = is_array($all) && is_int($all[$key] ?? null) ? $all[$key] : 0;
        }

        return [
            'version_id' => $r->version_id, 'version' => $r->version, 'numbers' => $numbers,
            'published_by_name' => $r->published_by_name, 'published_at' => $r->published_at, 'reason' => $r->reason,
        ];
    }

    private static function refusal(QueryException $e): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            '42501' => str_contains($message, 'step-up required')
                ? new StepUpRequired(self::STEP_UP_ACTION, null)
                : new SlaPolicyRefused('Only an administrator publishes an SLA policy version.', previous: $e),
            '22023', '23514', '23502', '23503', '22P02', '22003' => new InvalidArgumentException(
                'A policy version needs standard or urgent, known numbers within their ranges, an existing category or none, and a reason of 10 to 2000 characters.',
                previous: $e,
            ),
            default => $e,
        };
    }
}
