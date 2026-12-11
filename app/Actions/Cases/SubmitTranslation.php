<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A translator's translation of a request in their queue (screen C03,
 * Translation requests tab; issue #196; A19; Q66). Only a translator for
 * the text's language, who is not excluded from the case, submits it;
 * otherwise the request is not found. The rules are in
 * cases.submit_translation.
 */
final class SubmitTranslation
{
    /**
     * @return string the translation's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $requestId, string $text, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.submit_translation(?::uuid, ?, ?::inet)',
                [$requestId, $text, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'submit_translation');
        }
    }
}
