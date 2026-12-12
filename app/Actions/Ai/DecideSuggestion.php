<?php

namespace App\Actions\Ai;

use App\Domain\Ai\SuggestionNotFound;
use App\Domain\Ai\SuggestionRefused;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The C05 AI panel: a member of staff with a case role who sees the case
 * accepts or rejects a suggestion, once (D15; issue #301; ADR-0012 rule 7;
 * Q111). Accepting records the decision only; the action it suggests is
 * still taken by hand, with its own checks.
 */
final class DecideSuggestion
{
    /**
     * @throws TransitionRefused|SuggestionNotFound|SuggestionRefused
     */
    public function handle(StaffUser $user, string $suggestionId, bool $accept, ?string $sourceIp = null): void
    {
        try {
            StaffContext::run($user->id, fn (): array => DB::select(
                'SELECT ai.decide_suggestion(?::uuid, ?, ?::inet)',
                [$suggestionId, $accept ? 'accepted' : 'rejected', $sourceIp],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '42501' => new TransitionRefused('Only staff with a case role decide on a suggestion.', previous: $e),
                'P0002', '22P02' => new SuggestionNotFound('No such suggestion.', previous: $e),
                '55000' => new SuggestionRefused('This suggestion was already decided.', previous: $e),
                default => $e,
            };
        }
    }
}
