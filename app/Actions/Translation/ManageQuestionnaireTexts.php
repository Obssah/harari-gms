<?php

namespace App\Actions\Translation;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * Translations of questionnaire texts from the staff site (D04; issue
 * #258; Q96): a field's label or help, or an option's label, addressed as
 * "<field>.label", "<field>.help" or "<field>.option.<option>". A
 * translator or language reviewer for the locale drafts; a different
 * reviewer for the locale approves. The database checks the roles and the
 * English and writes the audit events, as for reference data (issue #100).
 */
final class ManageQuestionnaireTexts
{
    /** @return string the translation's id */
    public function edit(StaffUser $staff, string $versionId, string $key, string $locale, string $text, ?string $sourceIp = null): string
    {
        return StaffContext::run($staff->id, fn (): string => (string) DB::scalar(
            'SELECT config.edit_questionnaire_text(?::uuid, ?, ?, ?, ?::inet)',
            [$versionId, $key, $locale, $text, $sourceIp],
        ));
    }

    /** @return string the translation's id */
    public function approve(StaffUser $reviewer, string $versionId, string $key, string $locale, ?string $sourceIp = null): string
    {
        return StaffContext::run($reviewer->id, fn (): string => (string) DB::scalar(
            'SELECT config.approve_questionnaire_text(?::uuid, ?, ?, ?::inet)',
            [$versionId, $key, $locale, $sourceIp],
        ));
    }

    /**
     * Every text of a version in form order, with its English, its
     * translation if any, and whether that is approved, draft, stale or
     * missing.
     *
     * @return list<array{key: string, english: string, text: ?string, state: string}>
     */
    public function states(StaffUser $staff, string $versionId, string $locale): array
    {
        return StaffContext::run($staff->id, function () use ($versionId, $locale): array {
            /** @var list<object{text_key: string, english: string, text: ?string, state: string}> $rows */
            $rows = DB::select('SELECT text_key, english, text, state FROM config.questionnaire_text_states(?::uuid, ?)', [$versionId, $locale]);

            $list = [];
            foreach ($rows as $row) {
                $list[] = ['key' => $row->text_key, 'english' => $row->english, 'text' => $row->text, 'state' => $row->state];
            }

            return $list;
        });
    }
}
