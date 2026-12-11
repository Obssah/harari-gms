<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The translations asked for on a case, with the translation once made
 * (screen C05; issue #196). It runs in the staff RLS context, so a case
 * the person cannot see, or is excluded from, is not found. A
 * translation of a tombstoned case keeps who made it, without its text.
 */
final class ListCaseTranslations
{
    /**
     * @return list<array{request_id: string, source_kind: string, source_id: string, source_language: string, target_locale: string, requested_at: string, done_at: ?string, translation_id: ?string, text: ?string, translated_by: ?string}>
     *
     * @throws CaseNotFound
     */
    public function handle(StaffUser $user, string $caseId): array
    {
        return StaffContext::run($user->id, function () use ($caseId): array {
            if (DB::scalar('SELECT EXISTS (SELECT 1 FROM cases.cases WHERE id = ?::uuid)', [$caseId]) !== true) {
                throw new CaseNotFound('No such case.');
            }

            /** @var list<object{request_id: string, source_kind: string, source_id: string, source_language: string, target_locale: string, requested_at: string, done_at: ?string, translation_id: ?string, text: ?string, translated_by: ?string}> $rows */
            $rows = DB::select(
                'SELECT r.id AS request_id, r.source_kind, r.source_id, r.source_language, r.target_locale, r.requested_at, r.done_at,
                        t.id AS translation_id, t.text, t.translated_by
                 FROM cases.translation_requests r
                 LEFT JOIN cases.case_text_translations t ON t.request_id = r.id
                 WHERE r.case_id = ?::uuid
                 ORDER BY r.requested_at, r.id',
                [$caseId],
            );

            return array_map(fn (object $row): array => [
                'request_id' => $row->request_id,
                'source_kind' => $row->source_kind,
                'source_id' => $row->source_id,
                'source_language' => $row->source_language,
                'target_locale' => $row->target_locale,
                'requested_at' => $row->requested_at,
                'done_at' => $row->done_at,
                'translation_id' => $row->translation_id,
                'text' => $row->text,
                'translated_by' => $row->translated_by,
            ], $rows);
        });
    }
}
