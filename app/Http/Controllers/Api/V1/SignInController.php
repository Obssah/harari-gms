<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\PhoneSignIn;
use App\Domain\Identity\OtpCodeEnded;
use App\Domain\Identity\OtpLimitReached;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Phone OTP sign-in on /api/v1 (issue #376; threat model §5.3 pathways 2
 * and 4; Q145, Q147). Any Ethiopian mobile number may ask for a code, so
 * the answer never says whether an account exists. A right code answers a
 * session token, shown once; the app keeps it in the OS keystore.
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
}
