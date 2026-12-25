<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\AccountEmail;
use App\Actions\Citizen\AccountEmailChange;
use App\Actions\Citizen\AccountSessions;
use App\Domain\Identity\InvalidAccountField;
use App\Domain\Identity\MailCodeLimitReached;
use App\Domain\Identity\NotSignedIn;
use App\Domain\Messaging\ChannelPaused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * Confirming the email address of the signed-in citizen's account
 * (ADR-0046; issue #1135; threat model §16): a code is sent to the
 * account's own address, and the right code confirms it. Until then the
 * address opens nothing: no sign-in by it and no password reset.
 *
 * The account's holder can also give it another address, or none (issue
 * #1139; threat model §20): the current password is asked, the new
 * address is not confirmed, and its code is sent at once.
 *
 * The page shows the address with its name part hidden, to its own
 * signed-in holder only. The session holds only the mail's id and when
 * its code ends; neither the address nor the code is kept or logged.
 */
final class AccountEmailPage
{
    /** The session key that holds the open confirmation: the mail's id and when its code ends. */
    public const CONFIRM = 'citizen_email_confirm';

    /** How long a code may be typed (seconds), as the database says. */
    public const CODE_SECONDS = 900;

    /** POST /{locale}/account/email/code: a code to the account's own, unconfirmed address. */
    public function send(Request $request, AccountSessions $sessions, AccountEmail $emails): RedirectResponse
    {
        $token = SignedInAccount::token($request, $sessions);
        if ($token === null) {
            return redirect()->route('citizen.sign-in');
        }

        try {
            $mail = $emails->sendCode($token, app()->getLocale());
        } catch (NotSignedIn) {
            return redirect()->route('citizen.sign-in');
        } catch (ChannelPaused) {
            // The account page says so itself while email is paused.
            return self::toDetails();
        } catch (MailCodeLimitReached) {
            return self::toDetails()->withErrors(['email' => self::text('account.email.limit')]);
        }

        if ($mail === null) {
            // No address, or one already confirmed: nothing to send.
            return self::toDetails();
        }
        self::hold($request, $mail);

        return redirect()->route('citizen.account.email');
    }

    /** GET /{locale}/account/email: the code form, while the confirmation lasts. */
    public function code(Request $request, AccountSessions $sessions, AccountEmail $emails): Response|RedirectResponse
    {
        $token = SignedInAccount::token($request, $sessions);
        if ($token === null) {
            return redirect()->route('citizen.sign-in');
        }
        if (self::open($request) === null) {
            return self::toDetails();
        }

        try {
            $now = $emails->show($token);
        } catch (NotSignedIn) {
            return redirect()->route('citizen.sign-in');
        }
        if ($now['email'] === null || $now['confirmed']) {
            $request->session()->forget(self::CONFIRM);

            return self::toDetails();
        }

        return response()->view('citizen.account.confirm-email', [
            'address' => self::masked($now['email']),
            'made' => $request->session()->get(CitizenRegistration::MADE) === true,
        ]);
    }

    /** POST /{locale}/account/email: the right code confirms the address. */
    public function confirm(Request $request, AccountSessions $sessions, AccountEmail $emails): RedirectResponse
    {
        $token = SignedInAccount::token($request, $sessions);
        if ($token === null) {
            return redirect()->route('citizen.sign-in');
        }
        $mail = self::open($request);
        if ($mail === null) {
            return self::toDetails()->withErrors(['email' => self::text('account.email.ended')]);
        }

        try {
            $result = $emails->confirm($token, $mail, $request->string('code')->toString());
        } catch (InvalidArgumentException) {
            return redirect()->route('citizen.account.email')->withErrors(['code' => self::text('api.sign_in.code')]);
        }

        if ($result === AccountEmail::WRONG) {
            return redirect()->route('citizen.account.email')->withErrors(['code' => self::text('account.email.wrong')]);
        }
        $request->session()->forget(self::CONFIRM);

        return match ($result) {
            AccountEmail::CONFIRMED => self::toDetails()->with('status', self::text('account.email.confirmed')),
            AccountEmail::TAKEN => self::toDetails()->withErrors(['email' => self::text('account.email.taken')]),
            default => self::toDetails()->withErrors(['email' => self::text('account.email.ended')]),
        };
    }

    /** POST /{locale}/account/email/change: another address for the account, or none; the current password is asked. */
    public function change(Request $request, AccountSessions $sessions, AccountEmailChange $changes, AccountEmail $emails): RedirectResponse
    {
        $token = SignedInAccount::token($request, $sessions);
        if ($token === null) {
            return redirect()->route('citizen.sign-in');
        }

        $remove = $request->boolean('remove');
        $address = $remove ? null : trim($request->string('new_email')->toString());
        if ($address !== null && ($address === '' || mb_strlen($address) > 254)) {
            return self::toDetails()->withErrors(['new_email' => self::text('account.email.invalid')]);
        }

        try {
            // A password is used as typed (ASVS V6.2.8). Neither it nor the address is put back.
            $result = $changes->change($token, $request->string('email_password')->toString(), $address);
        } catch (InvalidAccountField) {
            return self::toDetails()->withErrors(['new_email' => self::text('account.email.invalid')]);
        }

        if ($result === AccountEmailChange::SET) {
            $request->session()->forget(self::CONFIRM);
            try {
                $mail = $emails->sendCode($token, app()->getLocale());
            } catch (ChannelPaused|MailCodeLimitReached|NotSignedIn) {
                $mail = null;
            }
            if ($mail === null) {
                // The address is on the account; its code can be asked for from the account page.
                return self::toDetails()->with('status', self::text('account.email.saved'));
            }
            self::hold($request, $mail);

            return redirect()->route('citizen.account.email');
        }
        if ($result === AccountEmailChange::REMOVED) {
            $request->session()->forget(self::CONFIRM);

            return self::toDetails()->with('status', self::text('account.email.removed'));
        }

        return match ($result) {
            AccountEmailChange::SAME => $remove ? self::toDetails() : self::toDetails()->withErrors(['new_email' => self::text('account.email.same')]),
            AccountEmailChange::LIMIT => self::toDetails()->withErrors(['new_email' => self::text('account.email.change_limit')]),
            AccountEmailChange::WRONG => self::toDetails()->withErrors(['email_password' => self::text('account.password.wrong')]),
            AccountEmailChange::PAUSED => self::toDetails()->withErrors(['email_password' => self::text('account.password.paused')]),
            default => redirect()->route('citizen.sign-in'),
        };
    }

    /** Remembers the mail a code was sent with, for as long as the code lasts. */
    public static function hold(Request $request, string $mail): void
    {
        $request->session()->put(self::CONFIRM, ['id' => $mail, 'until' => now()->addSeconds(self::CODE_SECONDS)->getTimestamp()]);
    }

    /** "f•••@example.org": the address with all but the first character of its name hidden. */
    public static function masked(string $email): string
    {
        $at = mb_strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '•••';
        }

        return mb_substr($email, 0, 1).'•••'.mb_substr($email, $at);
    }

    /** The mail of the open confirmation, or null once its time is over. */
    private static function open(Request $request): ?string
    {
        /** @var array{id: string, until: int}|null $held */
        $held = $request->session()->get(self::CONFIRM);
        if ($held === null || $held['until'] <= now()->getTimestamp()) {
            $request->session()->forget(self::CONFIRM);

            return null;
        }

        return $held['id'];
    }

    private static function toDetails(): RedirectResponse
    {
        return redirect()->to(route('citizen.account.details').'#email');
    }

    private static function text(string $key): string
    {
        $text = __($key);
        if (! is_string($text)) {
            throw new InvalidArgumentException("The text {$key} is not a string.");
        }

        return $text;
    }
}
