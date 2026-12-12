<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\AccountName;
use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\AddIdentity;
use App\Actions\Citizen\MyCases;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Identity\AccountSessionRow;
use App\Domain\Identity\MyCase;
use App\Domain\Identity\NotSignedIn;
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
 *
 * The account's name (issue #384; DPIA §4.2; Q151) is the citizen's own to
 * set or clear; the assigned officer sees it with the number (Q150).
 *
 * Adding the account's identity to an anonymous case (A23; issue #398;
 * Q158) takes the case's receipt proof in the body; it is one-way.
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

    /** GET /api/v1/account/name (operation showAccountName). */
    public function name(Request $request, AccountName $names): JsonResponse
    {
        try {
            return NoStore::json(['name' => $names->show($request->bearerToken())]);
        } catch (NotSignedIn) {
            return self::signedOut();
        }
    }

    /** PUT /api/v1/account/name (operation setAccountName). */
    public function setName(Request $request, AccountSessions $sessions, AccountName $names): JsonResponse
    {
        if ($sessions->check($request->bearerToken()) === null) {
            return self::signedOut();
        }
        /** @var array{name: string|null} $input */
        $input = $request->validate([
            'name' => ['present', 'nullable', 'string', 'max:100', 'regex:/^[^\p{C}]+$/u'],
        ]);

        try {
            $names->set($request->bearerToken(), $input['name']);
        } catch (NotSignedIn) {
            return self::signedOut();
        }

        return NoStore::json(['name' => $input['name']]);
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

    /** POST /api/v1/account/cases/{caseId}/identity (operation addIdentity). */
    public function addIdentity(Request $request, string $caseId, AddIdentity $identities): JsonResponse
    {
        /** @var array{proof: string} $input */
        $input = $request->validate([
            'proof' => ['required', 'string', 'max:512'],
        ]);

        try {
            $added = $identities->add($request->bearerToken(), $caseId, $input['proof']);
        } catch (NotSignedIn) {
            return self::signedOut();
        } catch (CaseNotFound) {
            return NoStore::json(['message' => __('api.case.not_found')], 404);
        } catch (TransitionNotAllowed) {
            return NoStore::json(['message' => __('api.case.not_now')], 409);
        }

        return NoStore::json([
            'case_id' => $caseId,
            'identity_mode' => 'identified',
            'proof' => $added['proof'],
            'proof_expires_at' => $added['expires_at']->format(DATE_RFC3339),
        ]);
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
