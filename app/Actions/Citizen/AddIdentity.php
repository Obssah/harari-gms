<?php

namespace App\Actions\Citizen;

use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Identity\NotSignedIn;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Adds the signed-in citizen's identity to an anonymous case they hold
 * the proof of (screen A23; issue #398; Q158). One-way: the case becomes
 * identified, shows in My grievances, and the officer on it can reach the
 * account (Q150). Nothing is sent to the case team about the change.
 */
final class AddIdentity
{
    /**
     * @return array{proof: string, expires_at: DateTimeImmutable} a 15-minute account proof for the case
     *
     * @throws NotSignedIn with no live session
     * @throws CaseNotFound for a wrong proof or a tombstoned case
     * @throws TransitionNotAllowed when the case is not anonymous, or is closed
     */
    public function add(#[\SensitiveParameter] ?string $token, string $caseId, #[\SensitiveParameter] string $proof): array
    {
        $hash = AccountSessions::hash($token) ?? throw new NotSignedIn;

        try {
            /** @var object{proof: string, expires_at: string} $row */
            $row = DB::transaction(fn () => DB::selectOne(
                'SELECT proof, expires_at FROM citizen.add_identity(?, ?::uuid, ?)',
                [$hash, $caseId, $proof],
            ));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '28000' => new NotSignedIn(previous: $e),
                'P0002' => new CaseNotFound('No such case.', previous: $e),
                '55000' => new TransitionNotAllowed('Only an open anonymous case takes an identity.', previous: $e),
                default => $e,
            };
        }

        return ['proof' => $row->proof, 'expires_at' => new DateTimeImmutable($row->expires_at)];
    }
}
