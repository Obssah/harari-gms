<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\AccountEmail;
use App\Actions\Citizen\AccountEmailChange;
use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\MailCodes;
use App\Domain\Identity\InvalidAccountField;
use App\Domain\Identity\MailCodeLimitReached;
use App\Domain\Identity\NotSignedIn;
use App\Domain\Messaging\ChannelPaused;
use App\Http\Controllers\Citizen\AccountEmailPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The email address of the signed-in citizen's account on /api/v1
 * (ADR-0046; issue #1145; threat model §16, §20, §23), with the session
 * token as a bearer token. An address opens nothing until its own code
 * confirms it: no sign-in by it and no password reset.
 *
 * The address is shown with its name part hidden ("f•••@example.org"),
 * as on the site, so a session token that leaks does not give it away.
 * Another address, or none, asks for the current password; the database
 * compares and counts it as at sign-in. Nothing typed is sent back or
 * logged.
 */
final class AccountEmailController
{
    /** GET /api/v1/account/email (operation showAccountEmail). */
    public function show(Request $request, AccountEmail $emails): JsonResponse
    {
        try {
            $now = $emails->show($request->bearerToken());
        } catch (NotSignedIn) {
            return self::signedOut();
        }

        return NoStore::json([
            'email' => $now['email'] === null ? null : AccountEmailPage::masked($now['email']),
            'confirmed' => $now['confirmed'],
        ]);
    }

    /** PUT /api/v1/account/email (operation setAccountEmail). */
    public function set(Request $request, AccountSessions $sessions, AccountEmailChange $changes, AccountEmail $emails): JsonResponse
    {
        if ($sessions->check($request->bearerToken()) === null) {
            return self::signedOut();
        }
        /** @var array{email: string|null, current_password?: string|null} $input */
        $input = $request->validate([
            'email' => ['present', 'nullable', 'string', 'max:254'],
            // A password is used as typed (ASVS V6.2.8).
            'current_password' => ['nullable', 'string'],
        ]);
        $address = $input['email'];

        try {
            $result = $changes->change($request->bearerToken(), $input['current_password'] ?? null, $address);
        } catch (InvalidAccountField) {
            throw ValidationException::withMessages(['email' => [__('account.email.invalid')]]);
        }

        if ($result === AccountEmailChange::SET && $address !== null) {
            // The address is on the account either way; its code can be asked for again with sendEmailCode.
            try {
                $mail = $emails->sendCode($request->bearerToken(), app()->getLocale());
            } catch (ChannelPaused|MailCodeLimitReached|NotSignedIn) {
                $mail = null;
            }

            return NoStore::json([
                'email' => AccountEmailPage::masked(trim($address)),
                'confirmed' => false,
                'email_confirmation' => $mail === null ? null : ['confirmation_id' => $mail, 'expires_in' => MailCodes::SECONDS],
            ]);
        }

        return match (true) {
            // Removed, or there was none to remove.
            $result === AccountEmailChange::REMOVED, $result === AccountEmailChange::SAME && $address === null => NoStore::json(['email' => null, 'confirmed' => false, 'email_confirmation' => null]),
            $result === AccountEmailChange::SAME => NoStore::json(['message' => __('account.email.same')], 409),
            $result === AccountEmailChange::LIMIT => NoStore::json(['message' => __('account.email.change_limit')], 429),
            $result === AccountEmailChange::WRONG => NoStore::json(['message' => __('account.password.wrong')], 403),
            $result === AccountEmailChange::PAUSED => NoStore::json(['message' => __('account.password.paused')], 429),
            default => self::signedOut(),
        };
    }

    /** POST /api/v1/account/email/code (operation sendEmailCode). */
    public function sendCode(Request $request, AccountEmail $emails): JsonResponse
    {
        try {
            $mail = $emails->sendCode($request->bearerToken(), app()->getLocale());
        } catch (NotSignedIn) {
            return self::signedOut();
        } catch (ChannelPaused) {
            return NoStore::json(['message' => __('account.email.off')], 503);
        } catch (MailCodeLimitReached) {
            return NoStore::json(['message' => __('account.email.limit')], 429);
        }

        if ($mail === null) {
            // No address, or one already confirmed: nothing to send.
            return NoStore::json(['message' => __('api.account.email_nothing')], 409);
        }

        return NoStore::json(['confirmation_id' => $mail, 'expires_in' => MailCodes::SECONDS], 202);
    }

    /** POST /api/v1/account/email/confirm (operation confirmAccountEmail). */
    public function confirm(Request $request, AccountSessions $sessions, AccountEmail $emails): JsonResponse
    {
        if ($sessions->check($request->bearerToken()) === null) {
            return self::signedOut();
        }
        /** @var array{confirmation_id: string, code: string} $input */
        $input = $request->validate([
            'confirmation_id' => ['required', 'string', 'uuid'],
            'code' => ['required', 'string', 'max:16'],
        ]);

        try {
            $result = $emails->confirm($request->bearerToken(), $input['confirmation_id'], $input['code']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['code' => [__('api.sign_in.code')]]);
        }

        return match ($result) {
            AccountEmail::CONFIRMED => NoStore::json(['confirmed' => true]),
            AccountEmail::WRONG => NoStore::json(['message' => __('account.email.wrong')], 403),
            AccountEmail::TAKEN => NoStore::json(['message' => __('account.email.taken')], 409),
            default => NoStore::json(['message' => __('account.email.ended')], 410),
        };
    }

    private static function signedOut(): JsonResponse
    {
        return NoStore::json(['message' => __('api.account.signed_out')], 401);
    }
}
