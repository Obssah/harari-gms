<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\AccountSessions;
use App\Domain\Identity\AccountSessionRow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The signed-in citizen's own sign-ins on /api/v1 (issue #376; ASVS V7.5;
 * Q147), with the session token from the sign-in as a bearer token. No
 * token, an unknown one and an ended one get the same 401.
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
