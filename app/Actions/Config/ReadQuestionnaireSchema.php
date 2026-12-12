<?php

namespace App\Actions\Config;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The schema a D04 edit starts from (issue #436): the questionnaire's
 * draft, or else its published version, or else its newest version.
 * Any member of staff reads questionnaires (#256).
 */
final class ReadQuestionnaireSchema
{
    /** @return ?array{fields: list<array<string, mixed>>} null when the questionnaire has no version */
    public function handle(StaffUser $user, string $questionnaireId): ?array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $questionnaireId) !== 1) {
            return null;
        }

        $schema = StaffContext::run($user->id, fn (): mixed => DB::scalar(
            "SELECT schema::text FROM config.questionnaire_versions
              WHERE questionnaire_id = ?::uuid
              ORDER BY status = 'draft' DESC, status = 'published' DESC, version DESC
              LIMIT 1",
            [$questionnaireId],
        ));
        if (! is_string($schema)) {
            return null;
        }

        /** @var array{fields: list<array<string, mixed>>} */
        return json_decode($schema, true, 32, JSON_THROW_ON_ERROR);
    }
}
