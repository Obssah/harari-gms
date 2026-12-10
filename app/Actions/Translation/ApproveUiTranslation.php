<?php

namespace App\Actions\Translation;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * A language reviewer for the locale approves another person's draft
 * (issue #92; i18n.md §4.1 rule 3). The database refuses their own string
 * and a draft made from older English (config.approve_ui_translation).
 */
final class ApproveUiTranslation
{
    /** @return string the translation's id */
    public function handle(StaffUser $reviewer, string $key, string $locale, ?string $sourceIp): string
    {
        return StaffContext::run($reviewer->id, fn (): string => (string) DB::scalar(
            'SELECT config.approve_ui_translation(?, ?, ?::inet)',
            [$key, $locale, $sourceIp],
        ));
    }
}
