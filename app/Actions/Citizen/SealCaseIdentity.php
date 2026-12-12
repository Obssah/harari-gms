<?php

namespace App\Actions\Citizen;

use App\Actions\Intake\SealIdentity;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Intake\ConfidentialIdentity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Seals a name, and optionally a contact, on an anonymous case the citizen
 * holds the proof of (screen A23 part b; issue #400; Q159). One-way: the
 * case becomes confidential, as if filed so (#74). The values are sealed
 * here, before anything leaves this process.
 */
final class SealCaseIdentity
{
    public function __construct(private readonly SealIdentity $seal) {}

    /**
     * @throws CaseNotFound for a wrong proof or a tombstoned case
     * @throws TransitionNotAllowed when the case is not anonymous, or is closed
     * @throws InvalidArgumentException when a representative's case lacks the represented person
     */
    public function seal(string $caseId, #[\SensitiveParameter] string $proof, ConfidentialIdentity $identity): void
    {
        $vault = json_encode($this->seal->handle($identity), JSON_THROW_ON_ERROR);

        try {
            DB::transaction(fn () => DB::select('SELECT citizen.seal_identity(?::uuid, ?, ?::jsonb)', [$caseId, $proof, $vault]));
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'P0002' => new CaseNotFound('No such case.', previous: $e),
                '55000' => new TransitionNotAllowed('Only an open anonymous case takes an identity.', previous: $e),
                '22023' => new InvalidArgumentException('The sealed values do not fit this case.', previous: $e),
                default => $e,
            };
        }
    }
}
