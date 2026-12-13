<?php

namespace App\Actions\Letters;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * A case's letters on the staff site (screen C15; issue #552; Q102):
 * the list, read under the letters' policy (staff see the letters of the
 * cases they see), and a supervisor's request for a letter again, through
 * cases.reissue_letter with a step-up.
 */
final class CaseLetters
{
    /** The step-up a supervisor gives to ask for a letter again. */
    public const STEP_UP_ACTION = 'case.reissue_letter';

    /**
     * The case's letters, oldest decision first, each copy after the one
     * it replaces. `current` is true for an issued letter no issued copy
     * replaces; `asked_again` when a copy of it has been asked for.
     *
     * @return list<array{id: string, kind: string, status: string, locale: ?string, issued_at: ?string, verify_code: ?string, content_sha256: ?string, content: ?array<string, mixed>, cleared: bool, reissue_of: ?string, reissue_reason: ?string, requested_by: ?string, current: bool, asked_again: bool}>
     *
     * @throws JsonException
     */
    public function list(StaffUser $user, string $caseId): array
    {
        /** @var list<object{id: string, kind: string, status: string, locale: ?string, issued_at: ?string, verify_code: ?string, content_sha256: ?string, content: ?string, cleared: bool, reissue_of: ?string, reissue_reason: ?string, requested_by: ?string, current: bool, asked_again: bool}> $rows */
        $rows = StaffContext::run($user->id, fn (): array => DB::select(
            "SELECT l.id, l.kind, l.status, l.locale, l.issued_at, l.verify_code, l.content_sha256, l.content::text AS content,
                    l.content_cleared_at IS NOT NULL AS cleared, l.reissue_of, l.reissue_reason, l.requested_by,
                    l.status = 'issued' AND NOT EXISTS (
                        SELECT 1 FROM cases.letters x WHERE x.reissue_of = l.id AND x.status = 'issued'
                    ) AS current,
                    EXISTS (SELECT 1 FROM cases.letters x WHERE x.reissue_of = l.id) AS asked_again
             FROM cases.letters l
             WHERE l.case_id = ?::uuid
             ORDER BY l.occasion_at, l.created_at, l.id",
            [$caseId],
        ));

        $letters = [];
        foreach ($rows as $row) {
            $content = $row->content === null ? null : json_decode($row->content, true, 512, JSON_THROW_ON_ERROR);
            $letters[] = [
                'id' => $row->id,
                'kind' => $row->kind,
                'status' => $row->status,
                'locale' => $row->locale,
                'issued_at' => $row->issued_at,
                'verify_code' => $row->verify_code,
                'content_sha256' => $row->content_sha256,
                'content' => is_array($content) ? $content : null,
                'cleared' => $row->cleared,
                'reissue_of' => $row->reissue_of,
                'reissue_reason' => $row->reissue_reason,
                'requested_by' => $row->requested_by,
                'current' => $row->current,
                'asked_again' => $row->asked_again,
            ];
        }

        return $letters;
    }

    /**
     * A supervisor asks for $letterId again, with a step-up already given:
     * the worker writes a new copy for the same decision. Returns the new
     * letter's id.
     *
     * @throws CaseNotFound when the letter is not one the person sees
     * @throws TransitionRefused when the person is not a supervisor
     * @throws TransitionNotAllowed when the letter is not the newest issued copy, or was asked for already
     * @throws StepUpRequired when the step-up is missing
     * @throws \InvalidArgumentException when the reason is not 10 to 2000 characters
     */
    public function reissue(StaffUser $supervisor, string $letterId, string $reason, ?string $sourceIp = null): string
    {
        try {
            return (string) StaffContext::run($supervisor->id, fn (): mixed => DB::scalar(
                'SELECT cases.reissue_letter(?::uuid, ?, ?::inet)',
                [$letterId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'reissue_letter', null, self::STEP_UP_ACTION);
        }
    }
}
