<?php

namespace App\Http\Middleware;

use App\Actions\Citizen\ProofOfWork;
use App\Http\Controllers\Api\V1\NoStore;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The adaptive proof-of-work check on a costly citizen route (issue #390;
 * ADR-0014; Q154). While the check is on, the request carries the solved
 * ALTCHA payload in X-Altcha, or the answer is 428 and the app fetches a
 * challenge from GET /api/v1/challenge. The edge sends
 * X-Gms-Challenge: required when its WAF flags the client; a client that
 * sends it itself only makes more work for itself.
 */
final class RequireProofOfWork
{
    public function __construct(private readonly ProofOfWork $proofOfWork) {}

    public function handle(Request $request, Closure $next, string $route): Response
    {
        $edgeFlagged = strtolower($request->headers->get('X-Gms-Challenge') ?? '') === 'required';

        if ($this->proofOfWork->required($route, $edgeFlagged) && ! $this->proofOfWork->accept($request->headers->get('X-Altcha'))) {
            return NoStore::json(['message' => __('api.error.proof_needed')], 428);
        }

        /** @var Response */
        return $next($request);
    }
}
