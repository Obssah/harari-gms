<?php

namespace App\Actions\Translation;

use App\Domain\Translation\TranslationAccessRefused;
use App\Domain\Translation\TranslationNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A translator or language reviewer for the locale saves a UI string
 * (issue #92; i18n.md §4.1). It is always a draft until someone else
 * approves it. The database checks the role, the placeholders and the
 * plural forms (config.edit_ui_translation), and writes the revision and
 * the audit event. Screen D14 and the import call this.
 */
final class EditUiTranslation
{
    /**
     * @return string the translation's id
     *
     * @throws TranslationAccessRefused|TranslationNotFound|InvalidArgumentException
     */
    public function handle(StaffUser $staff, string $key, string $locale, string $text, ?string $sourceIp): string
    {
        try {
            return StaffContext::run($staff->id, fn (): string => (string) DB::scalar(
                'SELECT config.edit_ui_translation(?, ?, ?, ?::inet)',
                [$key, $locale, $text, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TranslationErrors::map($e);
        }
    }
}
