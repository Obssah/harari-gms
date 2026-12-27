<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\FaydaSignIn;
use App\Actions\Citizen\PasswordSignIn;
use App\Actions\Citizen\PhoneSignIn;
use App\Domain\Identity\FaydaSignInFailed;
use App\Domain\Identity\FaydaUnavailable;
use App\Domain\Identity\OtpCodeEnded;
use App\Domain\Identity\OtpLimitReached;
use App\Domain\Intake\ContactAddress;
use App\Domain\Messaging\ChannelPaused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Phone OTP sign-in on /api/v1 (issue #376; threat model §5.3 pathways 2
 * and 4; Q145, Q147). Any Ethiopian mobile number may ask for a code, so
 * the answer never says whether an account exists. A right code answers a
 * session token, shown once; the app keeps it in the OS keystore.
 *
 * Fayda sign-in (issue #388; DPIA §4.2; Q152, Q153): the app opens the
 * eSignet address, keeps the sealed flow, and sends it back with the code
 * and state from eSignet's return. A flow that cannot finish is a 401; a
 * site without Fayda answers 503, and so does a phone code while an
 * administrator has paused SMS (D16; issue #1108).
 *
 * Sign-in with a password (ADR-0046; issue #1145; threat model §14, §23):
 * the account's Ethiopian mobile number, in the field `login`. An email
 * address no longer signs in (ADR-0050; issue #1254): like any text that
 * is not a mobile number it is a 422, before anything is looked up. No
 * account, a wrong password and an account paused after 5 wrong tries get
 * the same 401, after the same work.
 */
final class SignInController
{
    /** POST /api/v1/sign-in/phone (operation startPhoneSignIn). */
    public function start(Request $request, PhoneSignIn $signIn): JsonResponse
    {
        /** @var array{phone: string} $input */
        $input = $request->validate(['phone' => ['required', 'string', 'max:32']]);

        try {
            $challenge = $signIn->start($input['phone'], app()->getLocale());
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['phone' => [__('api.sign_in.phone')]]);
        } catch (OtpLimitReached) {
            return NoStore::json(['message' => __('api.sign_in.limit')], 429);
        } catch (ChannelPaused) {
            return NoStore::json(['message' => __('api.sms_off')], 503);
        }

        return NoStore::json(['challenge_id' => $challenge, 'expires_in' => 300], 202);
    }

    /** POST /api/v1/sign-in/phone/verify (operation verifyPhoneSignIn). */
    public function verify(Request $request, PhoneSignIn $signIn): JsonResponse
    {
        /** @var array{challenge_id: string, code: string} $input */
        $input = $request->validate([
            'challenge_id' => ['required', 'string', 'uuid'],
            'code' => ['required', 'string', 'max:16'],
        ]);

        try {
            $session = $signIn->verify($input['challenge_id'], $input['code']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['code' => [__('api.sign_in.code')]]);
        } catch (OtpCodeEnded) {
            return NoStore::json(['message' => __('api.sign_in.code_ended')], 410);
        }

        if ($session === null) {
            return NoStore::json(['message' => __('api.sign_in.wrong_code')], 401);
        }

        return NoStore::json([
            'session' => $session->token,
            'expires_at' => $session->expiresAt->format(DATE_RFC3339),
            'failed_tries' => $session->failedTries,
        ]);
    }

    /** POST /api/v1/sign-in/password (operation signInWithPassword). */
    public function password(Request $request, PasswordSignIn $signIn): JsonResponse
    {
        /** @var array{login: string, password: string} $input */
        $input = $request->validate([
            'login' => ['required', 'string', 'max:254'],
            // A password is used as typed (ASVS V6.2.8).
            'password' => ['required', 'string'],
        ]);

        if (! ContactAddress::isMobile($input['login'])) {
            throw ValidationException::withMessages(['login' => [__('api.sign_in.phone')]]);
        }

        $session = $signIn->signIn($input['login'], $input['password']);
        if ($session === null) {
            return NoStore::json(['message' => __('account.sign_in.wrong_password')], 401);
        }

        return NoStore::json([
            'session' => $session->token,
            'expires_at' => $session->expiresAt->format(DATE_RFC3339),
            'failed_tries' => $session->failedTries,
        ]);
    }

    /** POST /api/v1/sign-in/fayda (operation startFaydaSignIn). */
    public function startFayda(Request $request, FaydaSignIn $signIn): JsonResponse
    {
        $request->validate(['use_verified_name' => ['required', 'boolean']]);

        try {
            $start = $signIn->start($request->boolean('use_verified_name'), app()->getLocale());
        } catch (FaydaUnavailable) {
            return self::faydaUnavailable();
        }

        return NoStore::json([
            'authorization_url' => $start->authorizationUrl,
            'flow' => $start->flow,
            'expires_at' => $start->expiresAt->format(DATE_RFC3339),
        ]);
    }

    /** POST /api/v1/sign-in/fayda/verify (operation verifyFaydaSignIn). */
    public function verifyFayda(Request $request, FaydaSignIn $signIn): JsonResponse
    {
        /** @var array{flow: string, code: string, state: string} $input */
        $input = $request->validate([
            'flow' => ['required', 'string', 'max:4096'],
            'code' => ['required', 'string', 'max:2048'],
            'state' => ['required', 'string', 'max:256'],
        ]);

        try {
            $session = $signIn->finish($input['flow'], $input['code'], $input['state']);
        } catch (FaydaUnavailable) {
            return self::faydaUnavailable();
        } catch (FaydaSignInFailed) {
            return NoStore::json(['message' => __('api.sign_in.fayda_failed')], 401);
        }

        return NoStore::json([
            'session' => $session->token,
            'expires_at' => $session->expiresAt->format(DATE_RFC3339),
        ]);
    }

    private static function faydaUnavailable(): JsonResponse
    {
        return NoStore::json(['message' => __('api.sign_in.fayda_unavailable')], 503);
    }
}
