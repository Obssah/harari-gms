<?php

namespace App\Actions\Translation;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * Translations of reference data from the staff site (issue #100;
 * data-model.md §3.6): a translator or language reviewer for the locale
 * drafts; a different reviewer for the locale approves. The database
 * checks the roles, the allow-listed fields and the English, and writes
 * the audit events. $table is a schema-qualified name such as
 * "directory.offices".
 */
final class ManageReferenceTranslations
{
    /** @return string the translation's id */
    public function edit(StaffUser $staff, string $table, string $entityId, string $field, string $locale, string $text, ?string $sourceIp): string
    {
        return StaffContext::run($staff->id, fn (): string => (string) DB::scalar(
            'SELECT config.edit_reference_translation(?, ?::uuid, ?, ?, ?, ?::inet)',
            [$table, $entityId, $field, $locale, $text, $sourceIp],
        ));
    }

    /** @return string the translation's id */
    public function approve(StaffUser $reviewer, string $table, string $entityId, string $field, string $locale, ?string $sourceIp): string
    {
        return StaffContext::run($reviewer->id, fn (): string => (string) DB::scalar(
            'SELECT config.approve_reference_translation(?, ?::uuid, ?, ?, ?::inet)',
            [$table, $entityId, $field, $locale, $sourceIp],
        ));
    }
}
