<?php

namespace App\Actions\Config;

use App\Domain\Config\NoQuestionnaireDraft;
use App\Domain\Config\QuestionnaireChangeRefused;
use App\Domain\Config\QuestionnaireKeyTaken;
use App\Domain\Config\QuestionnaireNotFound;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

/**
 * Turns what the questionnaire functions raise into exceptions the D04
 * page can show (issue #256). A schema problem keeps the database's words,
 * which name the field at fault.
 */
final class QuestionnaireErrors
{
    public static function map(QueryException $e): Throwable
    {
        return match ($e->getCode()) {
            '42501' => new QuestionnaireChangeRefused('Only a content owner makes, changes or publishes a questionnaire.', previous: $e),
            'P0002' => new QuestionnaireNotFound('No such questionnaire.', previous: $e),
            '23505' => new QuestionnaireKeyTaken('Another questionnaire already has this key.', previous: $e),
            '55000' => new NoQuestionnaireDraft('There is no draft to publish.', previous: $e),
            '22023' => new InvalidArgumentException(
                preg_match('/questionnaire schema: ([^\n]+)/', $e->getMessage(), $m) === 1
                    ? 'The questionnaire is not sound: '.trim(preg_replace('/ \(Connection: .*$/', '', $m[1]) ?? $m[1]).'.'
                    : 'The questionnaire is not sound.',
                previous: $e,
            ),
            '23514', '23502', '22P02', '22001' => new InvalidArgumentException(
                'A questionnaire needs a key of lowercase letters, digits and underscores and a name of 2 to 160 characters.',
                previous: $e,
            ),
            default => $e,
        };
    }
}
