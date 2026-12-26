<?php

namespace App\Actions\Cases;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The roll-up above the corrective actions (screen C16; issue #1210): for
 * each root cause that is the newest tag of a case the person may see,
 * how many such cases there are and their lead offices, by name. Read in
 * the person's RLS context, so a case they may not see is not counted;
 * a tag holds only a code, so a tombstoned case they still see counts.
 * The most cases first, then by label.
 */
final class RootCauseRollUp
{
    /**
     * @return list<array{code: string, label: string, kind: string, cases: int, offices: list<string>, without_office: int}>
     */
    public function handle(StaffUser $user): array
    {
        /** @var list<object{code: string, label: string, kind: string, cases: int, offices: string, without_office: int}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "SELECT r.code, r.label, r.kind, count(*)::int AS cases,
                    coalesce(json_agg(DISTINCT o.name ORDER BY o.name) FILTER (WHERE o.name IS NOT NULL), '[]')::text AS offices,
                    count(*) FILTER (WHERE c.lead_office_id IS NULL)::int AS without_office
               FROM (SELECT DISTINCT ON (t.case_id) t.case_id, t.code
                       FROM cases.root_cause_tags t
                      ORDER BY t.case_id, t.tagged_at DESC, t.id DESC) l
               JOIN cases.cases c ON c.id = l.case_id
               JOIN config.root_causes r ON r.code = l.code
               LEFT JOIN directory.offices o ON o.id = c.lead_office_id
              GROUP BY r.code, r.label, r.kind
              ORDER BY count(*) DESC, r.label, r.code",
        ));

        return array_map(fn (object $row): array => [
            'code' => $row->code,
            'label' => $row->label,
            'kind' => $row->kind,
            'cases' => $row->cases,
            'offices' => self::names($row->offices),
            'without_office' => $row->without_office,
        ], $rows);
    }

    /** @return list<string> */
    private static function names(string $json): array
    {
        $names = json_decode($json, true);

        return is_array($names) ? array_values(array_filter($names, 'is_string')) : [];
    }
}
