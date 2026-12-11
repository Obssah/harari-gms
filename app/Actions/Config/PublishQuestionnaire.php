<?php

namespace App\Actions\Config;

use App\Domain\Config\NoQuestionnaireDraft;
use App\Domain\Config\QuestionnaireChangeRefused;
use App\Domain\Config\QuestionnaireNotFound;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A content owner publishes a questionnaire's draft (D04; issue #256;
 * Q95). The version it replaces is retired; cases filed with it keep it.
 */
final class PublishQuestionnaire
{
    /**
     * @return string the published version's id
     *
     * @throws QuestionnaireChangeRefused|QuestionnaireNotFound|NoQuestionnaireDraft
     */
    public function handle(StaffUser $contentOwner, string $questionnaireId, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($contentOwner->id, fn (): string => (string) DB::scalar(
                'SELECT config.publish_questionnaire(?::uuid, ?::inet)',
                [$questionnaireId, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw QuestionnaireErrors::map($e);
        }
    }
}
