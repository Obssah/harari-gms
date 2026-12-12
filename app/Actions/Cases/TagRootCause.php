<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\QueueNotAllowed;
use App\Domain\Cases\RootCauseTagRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Case-handling staff give a case its confirmed root cause from the active
 * list (staff-console-map.md C16, TagRootCause; FM-082; issue #307; Q114).
 * A new tag replaces the old one, which stays as the case's history. The
 * rules are in cases.tag_root_cause.
 */
final class TagRootCause
{
    /**
     * @return string the tag's id
     *
     * @throws QueueNotAllowed|CaseNotFound|RootCauseTagRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $code, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.tag_root_cause(?::uuid, ?, ?::inet)',
                [$caseId, $code, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '42501' => new QueueNotAllowed('Root causes are tagged by case-handling staff.', previous: $e),
                'P0002', '22P02' => new CaseNotFound('No such case.', previous: $e),
                '55000' => new RootCauseTagRefused(
                    str_contains($e->errorInfo[2] ?? '', 'already')
                        ? 'The case already has this root cause.'
                        : 'A case is tagged once it has left triage.',
                    previous: $e,
                ),
                '22023' => new InvalidArgumentException('Choose an active root cause from the list.', previous: $e),
                default => $e,
            };
        }
    }

    /**
     * The case's tags, newest first; the first is its root cause. Empty
     * for a case the person cannot see.
     *
     * @return list<array{id: string, code: string, kind: string, label: string, tagged_by: string, tagged_role: string, tagged_at: string, current: bool}>
     */
    public function history(StaffUser $user, string $caseId): array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $caseId) !== 1) {
            return [];
        }

        return StaffContext::run($user->id, function () use ($caseId): array {
            /** @var list<object{id: string, code: string, kind: string, label: string, tagged_by: string, tagged_role: string, tagged_at: string}> $rows */
            $rows = DB::select(
                'SELECT t.id, t.code, r.kind, r.label, t.tagged_by, t.tagged_role, t.tagged_at
                 FROM cases.root_cause_tags t
                 JOIN config.root_causes r ON r.code = t.code
                 WHERE t.case_id = ?::uuid
                 ORDER BY t.tagged_at DESC, t.id DESC',
                [$caseId],
            );

            $list = [];
            foreach ($rows as $i => $row) {
                $list[] = [
                    'id' => $row->id,
                    'code' => $row->code,
                    'kind' => $row->kind,
                    'label' => $row->label,
                    'tagged_by' => $row->tagged_by,
                    'tagged_role' => $row->tagged_role,
                    'tagged_at' => $row->tagged_at,
                    'current' => $i === 0,
                ];
            }

            return $list;
        });
    }
}
