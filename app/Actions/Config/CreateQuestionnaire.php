<?php

namespace App\Actions\Config;

use App\Domain\Config\QuestionnaireChangeRefused;
use App\Domain\Config\QuestionnaireKeyTaken;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A content owner makes a questionnaire with its first draft (D04; issue
 * #256; Q95). The database checks the schema: fields of type text, choice,
 * date, yes_no or office, each with a key and a label, options for a
 * choice, and a show_if on an earlier choice or yes/no field.
 */
final class CreateQuestionnaire
{
    /**
     * @param  array{fields: list<array<string, mixed>>}  $schema
     * @return string the questionnaire's id
     *
     * @throws QuestionnaireChangeRefused|QuestionnaireKeyTaken|InvalidArgumentException
     */
    public function handle(StaffUser $contentOwner, string $key, string $name, array $schema, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($contentOwner->id, fn (): string => (string) DB::scalar(
                'SELECT config.create_questionnaire(?, ?, ?::jsonb, ?::inet)',
                [$key, $name, json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $sourceIp],
            ));
        } catch (QueryException $e) {
            throw QuestionnaireErrors::map($e);
        }
    }
}
