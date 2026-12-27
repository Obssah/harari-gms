<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\MailCodes;
use App\Actions\Citizen\PasswordReset;
use App\Domain\Identity\InvalidAccountField;
use App\Domain\Intake\ContactAddress;
use App\Domain\Messaging\ChannelPaused;
use App\Rules\CitizenPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * A forgotten password on /api/v1 (ADR-0046; issue #1145; threat model
 * §16, §23): a code sent to the account's confirmed email address, then a
 * new password. There is no reset by SMS until SMS is connected.
 *
 * The first step takes the account's mobile number only, in the field
 * `login` (ADR-0050; issue #1254): any other text is a 422, before
 * anything is looked up. It answers the same for every number: a reset
 * id, whether or not a code was sent, so the answer does not tell who has
 * an account. It is held to the sign-in limit and its
 * proof-of-work check. A wrong code, an ended one and an unknown reset id
 * get the same 401. Nothing typed is sent back or logged.
 */
final class PasswordResetController
{
    /** POST /api/v1/password-reset (operation startPasswordReset). */
    public function start(Request $request, PasswordReset $reset): JsonResponse
    {
        /** @var array{login: string} $input */
        $input = $request->validate(['login' => ['required', 'string', 'max:254']]);
        if (! ContactAddress::isMobile($input['login'])) {
            throw ValidationException::withMessages(['login' => [__('api.sign_in.phone')]]);
        }

        try {
            $mail = $reset->start($input['login'], app()->getLocale());
        } catch (ChannelPaused) {
            return NoStore::json(['message' => __('account.forgot.email_off')], 503);
        }

        return NoStore::json(['reset_id' => $mail, 'expires_in' => MailCodes::SECONDS], 202);
    }

    /** POST /api/v1/password-reset/finish (operation finishPasswordReset). */
    public function finish(Request $request, PasswordReset $reset): SymfonyResponse
    {
        /** @var array{reset_id: string, code: string, password: string} $input */
        $input = $request->validate([
            'reset_id' => ['required', 'string', 'uuid'],
            'code' => ['required', 'string', 'max:16'],
            // A password is used as typed (ASVS V6.2.8); its own rule says how long it may be.
            'password' => ['required', 'string'],
        ]);

        $problem = CitizenPassword::problem($input['password']);
        if ($problem !== null) {
            throw ValidationException::withMessages(['password' => [RegistrationController::passwordProblem($problem)]]);
        }

        try {
            $done = $reset->finish($input['reset_id'], $input['code'], $input['password']);
        } catch (InvalidAccountField) {
            throw ValidationException::withMessages(['password' => [__('account.create.password_length')]]);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['code' => [__('api.sign_in.code')]]);
        }

        // The password is set, and every sign-in of the account has ended.
        return $done ? new Response(status: 204) : NoStore::json(['message' => __('account.reset.wrong')], 401);
    }
}
