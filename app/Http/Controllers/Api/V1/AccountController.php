<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\MyCases;
use App\Domain\Identity\AccountSessionRow;
use App\Domain\Identity\MyCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The signed-in citizen's own sign-ins on /api/v1 (issue #376; ASVS V7.5;
 * Q147), with the session token from the sign-in as a bearer token. No
 * token, an unknown one and an ended one get the same 401.
 *
 * My grievances (A25; issue #380; Q149) lists the account's identified
 * cases, each with an account proof for the case routes.
 */
final class AccountController
{
    /** GET /api/v1/account/sign-ins (operation listSignIns). */
    public function signIns(Request $request, AccountSessions $sessions): JsonResponse
    {
        if ($sessions->check($request->bearerToken()) === null) {
            return self::signedOut();
        }

        return NoStore::json(['sign_ins' => array_map(fn (AccountSessionRow $row): array => [
            'id' => $row->sessionId,
            'created_at' => $row->createdAt->format(DATE_RFC3339),
            'last_used_at' => $row->lastUsedAt->format(DATE_RFC3339),
            'expires_at' => $row->expiresAt->format(DATE_RFC3339),
            'current' => $row->current,
        ], $sessions->list($request->bearerToken()))]);
    }

    /** GET /api/v1/account/cases (operation listMyCases). */
    public function cases(Request $request, AccountSessions $sessions, MyCases $cases): JsonResponse
    {
        if ($sessions->check($request->bearerToken()) === null) {
            return self::signedOut();
        }

        return NoStore::json(['cases' => array_map(fn (MyCase $case): array => [
            'case_id' => $case->caseId,
            'reference' => $case->reference,
            'public_stage' => $case->publicStage,
            'filed_at' => $case->filedAt->format(DATE_RFC3339),
            'proof' => $case->proof,
            'proof_expires_at' => $case->proofExpiresAt->format(DATE_RFC3339),
        ], $cases->list($request->bearerToken()))]);
    }

    /** DELETE /api/v1/account/sign-ins/{signInId} (operation endSignIn). */
    public function endSignIn(Request $request, string $signInId, AccountSessions $sessions): SymfonyResponse
    {
        if ($sessions->check($request->bearerToken()) === null) {
            return self::signedOut();
        }

        return $sessions->end($request->bearerToken(), $signInId)
            ? new Response(status: 204)
            : NoStore::json(['message' => __('api.account.sign_in_not_found')], 404);
    }

    /** POST /api/v1/sign-out (operation signOut). */
    public function signOut(Request $request, AccountSessions $sessions): SymfonyResponse
    {
        return $sessions->signOut($request->bearerToken()) ? new Response(status: 204) : self::signedOut();
    }

    private static function signedOut(): JsonResponse
    {
        return NoStore::json(['message' => __('api.account.signed_out')], 401);
    }
}
