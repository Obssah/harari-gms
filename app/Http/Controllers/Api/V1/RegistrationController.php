<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\AccountEmail;
use App\Actions\Citizen\AccountRegistration;
use App\Actions\Citizen\MailCodes;
use App\Domain\Identity\AccountLimitReached;
use App\Domain\Identity\InvalidAccountField;
use App\Domain\Identity\MailCodeLimitReached;
use App\Domain\Identity\NotSignedIn;
use App\Domain\Messaging\ChannelPaused;
use App\Rules\CitizenPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A new citizen account on /api/v1 (ADR-0046; issue #1145; threat model
 * §14, §23): a name, a phone number and a password, and an email address
 * if the citizen gives one. The answer is the account's first sign-in, as
 * a right sign-in gives it. With an address, a code to confirm it is sent
 * at once; the account works without it.
 *
 * The answer says when a number already has an account (409): sign-up
 * cannot hide that, so the route is held to the sign-in limit and its
 * proof-of-work check. Nothing typed is sent back or logged.
 */
final class RegistrationController
{
    /** POST /api/v1/account (operation registerAccount). */
    public function __invoke(Request $request, AccountRegistration $accounts, AccountEmail $emails): JsonResponse
    {
        /** @var array{name: string, phone: string, email?: string|null, password: string} $input */
        $input = $request->validate([
            'name' => ['required', 'string'],
            'phone' => ['required', 'string', 'max:32'],
            'email' => ['nullable', 'string', 'max:254'],
            // A password is used as typed (ASVS V6.2.8); its own rule says how long it may be.
            'password' => ['required', 'string'],
        ]);
        $address = $input['email'] ?? null;

        $problem = CitizenPassword::problem($input['password']);
        if ($problem !== null) {
            throw ValidationException::withMessages(['password' => [self::passwordProblem($problem)]]);
        }

        try {
            $session = $accounts->register($input['name'], $input['phone'], $address, $input['password'], app()->getLocale());
        } catch (InvalidAccountField $e) {
            throw ValidationException::withMessages(match ($e->field) {
                'name' => ['name' => [__('account.details.name_invalid')]],
                'email' => ['email' => [__('account.create.email_invalid')]],
                'password' => ['password' => [__('account.create.password_length')]],
                default => ['phone' => [__('api.sign_in.phone')]],
            });
        } catch (AccountLimitReached) {
            return NoStore::json(['message' => __('account.create.limit')], 429);
        }

        if ($session === null) {
            return NoStore::json(['message' => __('account.create.taken')], 409);
        }

        $mail = null;
        if ($address !== null) {
            // The account is made either way; a code can be asked for again with sendEmailCode.
            try {
                $mail = $emails->sendCode($session->token, app()->getLocale());
            } catch (ChannelPaused|MailCodeLimitReached|NotSignedIn) {
                $mail = null;
            }
        }

        return NoStore::json([
            'session' => $session->token,
            'expires_at' => $session->expiresAt->format(DATE_RFC3339),
            'email_confirmation' => $mail === null ? null : ['confirmation_id' => $mail, 'expires_in' => MailCodes::SECONDS],
        ], 201);
    }

    /** The words for a password that cannot be used: 'length' or 'breached'. */
    public static function passwordProblem(string $problem): mixed
    {
        return $problem === 'breached' ? __('account.create.password_breached') : __('account.create.password_length');
    }
}
