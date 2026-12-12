<?php

namespace App\Actions\Ai;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The suggestions on a case, newest first, for the C05 AI panel (D15;
 * issue #301; Q111). Row-level security shows only a case the person
 * sees; for any other case the list is empty. The case's own text stays
 * next to them on C05 (ADR-0012 rule 7).
 */
final class ListCaseSuggestions
{
    /**
     * @return list<array{id: string, capability: string, locale: string, model: string, model_version: string, output: array<string, mixed>, created_at: string, decision: ?string, decided_by_name: ?string, decided_at: ?string}>
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $caseId) !== 1) {
            return [];
        }

        /** @var list<object{id: string, capability: string, locale: string, model: string, model_version: string, output: string, created_at: string, decision: ?string, decided_by_name: ?string, decided_at: ?string}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            'SELECT s.id, s.capability, s.locale, s.model, s.model_version, s.output::text AS output, s.created_at,
                    s.decision, u.name AS decided_by_name, s.decided_at
             FROM ai.suggestions s
             LEFT JOIN access.staff_users u ON u.id = s.decided_by
             WHERE s.case_id = ?::uuid
             ORDER BY s.created_at DESC, s.id DESC',
            [$caseId],
        ));

        return array_map(function (object $r): array {
            /** @var array<string, mixed> $output */
            $output = json_decode($r->output, true, 32, JSON_THROW_ON_ERROR);

            return [
                'id' => $r->id,
                'capability' => $r->capability,
                'locale' => $r->locale,
                'model' => $r->model,
                'model_version' => $r->model_version,
                'output' => $output,
                'created_at' => $r->created_at,
                'decision' => $r->decision,
                'decided_by_name' => $r->decided_by_name,
                'decided_at' => $r->decided_at,
            ];
        }, $rows);
    }
}
