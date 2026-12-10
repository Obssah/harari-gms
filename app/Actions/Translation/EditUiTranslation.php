<?php

namespace App\Actions\Translation;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * A translator or language reviewer for the locale saves a UI string
 * (issue #92; i18n.md §4.1). It is always a draft until someone else
 * approves it. The database checks the role, the placeholders and the
 * plural forms (config.edit_ui_translation), and writes the revision and
 * the audit event. Screen D14 and the import call this.
 */
final class EditUiTranslation
{
    /** @return string the translation's id */
    public function handle(StaffUser $staff, string $key, string $locale, string $text, ?string $sourceIp): string
    {
        return StaffContext::run($staff->id, fn (): string => (string) DB::scalar(
            'SELECT config.edit_ui_translation(?, ?, ?, ?::inet)',
            [$key, $locale, $text, $sourceIp],
        ));
    }
}
