<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\AccountEmail;
use App\Actions\Citizen\AccountRegistration;
use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\ProofOfWork;
use App\Domain\Identity\AccountLimitReached;
use App\Domain\Identity\InvalidAccountField;
use App\Domain\Identity\MailCodeLimitReached;
use App\Domain\Identity\NotSignedIn;
use App\Domain\Messaging\ChannelPaused;
use App\Rules\CitizenPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * Create a citizen account on the web (ADR-0046; issue #1118; Q302): a
 * name, a phone number and a password, and an email address if the
 * citizen gives one. No SMS code is asked while SMS is not connected.
 * With an address, a code to confirm it is sent at once and the citizen
 * is taken to the form for it (issue #1135); they may leave that for
 * later, and the account works without it.
 *
 * Only the name is put back into the form after a refusal. The number,
 * the address and the password are never put back, kept in the session or
 * logged. The form says when a number already has an account: sign-up
 * cannot hide that, so the form is held to the sign-in limit and counts
 * towards its proof-of-work check (threat model §14).
 */
final class CitizenRegistration
{
    /** The flash key that tells the form to load the proof-of-work script. */
    public const CHECK = 'citizen_register_check';

    /** The flash key that says the account was made a moment ago. */
    public const MADE = 'citizen_account_made';

    /** GET /{locale}/account/create: the form, or My grievances once signed in. */
    public function form(Request $request, AccountSessions $sessions): Response|RedirectResponse
    {
        if (SignedInAccount::token($request, $sessions) !== null) {
            return redirect()->route('citizen.account');
        }

        return response()->view('citizen.account.create', [
            'checkNeeded' => $request->session()->get(self::CHECK) === true,
        ]);
    }

    /** POST /{locale}/account/create: the account, signed in at once; with an address, on to the code that confirms it. */
    public function send(Request $request, AccountRegistration $accounts, ProofOfWork $proofOfWork, AccountEmail $emails): RedirectResponse
    {
        $name = trim($request->string('name')->toString());
        $phone = trim($request->string('phone')->toString());
        $email = trim($request->string('email')->toString());
        // A password is used as typed (ASVS V6.2.8).
        $password = $request->string('password')->toString();

        if ($phone === '' || mb_strlen($phone) > 32) {
            return self::back($name, 'phone', 'account.phone.invalid');
        }
        if (mb_strlen($email) > 254) {
            return self::back($name, 'email', 'account.create.email_invalid');
        }
        $problem = CitizenPassword::problem($password);
        if ($problem !== null) {
            return self::back($name, 'password', 'account.create.password_'.$problem);
        }

        $edgeFlagged = strtolower($request->headers->get('X-Gms-Challenge') ?? '') === 'required';
        if ($proofOfWork->required('sign-in', $edgeFlagged) && ! $proofOfWork->accept($request->string('altcha')->toString() ?: null)) {
            return self::back($name, 'phone', 'account.sign_in.check_needed')->with(self::CHECK, true);
        }

        try {
            $session = $accounts->register($name, $phone, $email === '' ? null : $email, $password, app()->getLocale());
        } catch (InvalidAccountField $e) {
            return match ($e->field) {
                'name' => self::back($name, 'name', 'account.details.name_invalid'),
                'email' => self::back($name, 'email', 'account.create.email_invalid'),
                'password' => self::back($name, 'password', 'account.create.password_length'),
                default => self::back($name, 'phone', 'account.phone.invalid'),
            };
        } catch (AccountLimitReached) {
            return self::back($name, 'phone', 'account.create.limit');
        }

        if ($session === null) {
            return self::back($name, 'phone', 'account.create.taken');
        }

        $request->session()->regenerate();
        $request->session()->put(SignedInAccount::SESSION, ['token' => $session->token, 'expires_at' => $session->expiresAt->getTimestamp()]);

        if ($email !== '') {
            // The account is made either way; a code can be asked for again from the account page.
            try {
                $mail = $emails->sendCode($session->token, app()->getLocale());
            } catch (ChannelPaused|MailCodeLimitReached|NotSignedIn) {
                $mail = null;
            }
            if ($mail !== null) {
                AccountEmailPage::hold($request, $mail);

                return redirect()->route('citizen.account.email')->with(self::MADE, true);
            }
        }

        return redirect()->route('citizen.account')->with(self::MADE, true);
    }

    private static function back(string $name, string $field, string $key): RedirectResponse
    {
        $text = __($key);
        if (! is_string($text)) {
            throw new InvalidArgumentException("The text {$key} is not a string.");
        }
        $keep = mb_strlen($name) <= AccountRegistration::NAME_MAX && preg_match('/^[^\p{C}]*$/u', $name) === 1 ? $name : '';

        return redirect()->route('citizen.account.create')->withErrors([$field => $text])->withInput(['name' => $keep]);
    }
}
