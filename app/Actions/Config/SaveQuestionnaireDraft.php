<?php

namespace App\Actions\Config;

use App\Domain\Config\QuestionnaireChangeRefused;
use App\Domain\Config\QuestionnaireNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A content owner saves a questionnaire's draft (D04; issue #256; Q95):
 * the draft there is changes, or the next version starts from this
 * schema. A published version never changes.
 */
final class SaveQuestionnaireDraft
{
    /**
     * @param  array{fields: list<array<string, mixed>>}  $schema
     * @return string the draft version's id
     *
     * @throws QuestionnaireChangeRefused|QuestionnaireNotFound|InvalidArgumentException
     */
    public function handle(StaffUser $contentOwner, string $questionnaireId, array $schema, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($contentOwner->id, fn (): string => (string) DB::scalar(
                'SELECT config.save_questionnaire_draft(?::uuid, ?::jsonb, ?::inet)',
                [$questionnaireId, json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $sourceIp],
            ));
        } catch (QueryException $e) {
            throw QuestionnaireErrors::map($e);
        }
    }
}
