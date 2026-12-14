<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Asks a human translator for a citizen's text in another language
 * (screen C05; issue #196; i18n.md §3.1; A19; Q66). The text is the case
 * description (kind case_description, source the case's id) or a citizen
 * message (kind message, source the message's id), or a citizen's voice
 * note (kind voice_note, source the evidence item's id, in the language
 * $spoken the person names: ADR-0038; Q287). The original is never
 * changed. The rules are in cases.request_translation.
 */
final class RequestTranslation
{
    /**
     * @return string the request's id
     *
     * @throws CaseNotFound|TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $caseId, string $kind, string $sourceId, string $targetLocale, ?string $sourceIp = null, ?string $spoken = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.request_translation(?::uuid, ?, ?::uuid, ?, ?::inet, ?)',
                [$caseId, $kind, $sourceId, $targetLocale, $sourceIp, $spoken],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'request_translation', $caseId);
        }
    }
}
