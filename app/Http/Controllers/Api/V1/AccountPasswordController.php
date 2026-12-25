<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\AccountPassword;
use App\Actions\Citizen\AccountSessions;
use App\Domain\Identity\InvalidAccountField;
use App\Domain\Identity\NotSignedIn;
use App\Rules\CitizenPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The password of the signed-in citizen's account on /api/v1 (ADR-0046;
 * issue #1145; threat model §20, §23), with the session token as a bearer
 * token: whether the account has one, and changing it.
 *
 * A change asks for the current password; the database compares it as at
 * sign-in, counts a wrong one and pauses the account for 15 minutes at
 * every 5th. An account made with an SMS code has none and sets its
 * first. A changed password ends every sign-in of the account, this
 * token too: the app signs in again. Neither password is sent back or
 * logged.
 */
final class AccountPasswordController
{
    /** GET /api/v1/account/password (operation showAccountPassword). */
    public function show(Request $request, AccountPassword $passwords): JsonResponse
    {
        try {
            return NoStore::json(['has_password' => $passwords->has($request->bearerToken())]);
        } catch (NotSignedIn) {
            return self::signedOut();
        }
    }

    /** PUT /api/v1/account/password (operation changeAccountPassword). */
    public function set(Request $request, AccountSessions $sessions, AccountPassword $passwords): SymfonyResponse
    {
        if ($sessions->check($request->bearerToken()) === null) {
            return self::signedOut();
        }
        /** @var array{current_password?: string|null, password: string} $input */
        $input = $request->validate([
            // A password is used as typed (ASVS V6.2.8); the new one's own rule says how long it may be.
            'current_password' => ['nullable', 'string'],
            'password' => ['required', 'string'],
        ]);
        $current = $input['current_password'] ?? null;

        $problem = CitizenPassword::problem($input['password']);
        if ($problem !== null) {
            throw ValidationException::withMessages(['password' => [RegistrationController::passwordProblem($problem)]]);
        }
        if (is_string($current) && hash_equals($current, $input['password'])) {
            throw ValidationException::withMessages(['password' => [__('account.password.same')]]);
        }

        try {
            $result = $passwords->change($request->bearerToken(), $current, $input['password'], app()->getLocale());
        } catch (InvalidAccountField) {
            throw ValidationException::withMessages(['password' => [__('account.create.password_length')]]);
        }

        return match ($result) {
            // Every sign-in of the account has ended, this token too.
            AccountPassword::CHANGED => new Response(status: 204),
            AccountPassword::WRONG => NoStore::json(['message' => __('account.password.wrong')], 403),
            AccountPassword::PAUSED => NoStore::json(['message' => __('account.password.paused')], 429),
            default => self::signedOut(),
        };
    }

    private static function signedOut(): JsonResponse
    {
        return NoStore::json(['message' => __('api.account.signed_out')], 401);
    }
}
