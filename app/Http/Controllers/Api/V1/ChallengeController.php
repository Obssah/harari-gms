<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\ProofOfWork;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/challenge (operation getChallenge; issue #390; ADR-0014):
 * a fresh ALTCHA proof-of-work challenge. The site stores nothing until a
 * solution comes back in X-Altcha.
 */
final class ChallengeController
{
    public function __invoke(ProofOfWork $proofOfWork): JsonResponse
    {
        return NoStore::json($proofOfWork->challenge());
    }
}
