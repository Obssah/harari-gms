<?php

namespace App\Actions\Cases;

use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A member of staff declares a conflict of interest about an official in
 * the directory rather than a case (screen C11; issue #228;
 * domain-model.md §5 rules 1 and 5; Q82). From then on they are excluded
 * from every case that names the official as a reported party, now or
 * later, until a supervisor clears the declaration. It does not say
 * whether any case names the official. The rules are in
 * cases.declare_conflict_about_official.
 */
final class DeclareConflictAboutOfficial
{
    /**
     * @return string the declaration's id
     *
     * @throws TransitionNotAllowed|TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, string $officialId, string $reason, ?string $sourceIp = null): string
    {
        try {
            return StaffContext::run($user->id, fn (): string => (string) DB::scalar(
                'SELECT cases.declare_conflict_about_official(?::uuid, ?, ?::inet)',
                [$officialId, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'declare_conflict_about_official');
        }
    }
}
