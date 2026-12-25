<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\AccountPassword;
use App\Actions\Citizen\AccountSessions;
use App\Domain\Identity\InvalidAccountField;
use App\Rules\CitizenPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Changing the password of the signed-in citizen's account (ADR-0046;
 * issue #1139; threat model §20): the current password, then the new
 * one. An account made with an SMS code has no password and sets its
 * first one.
 *
 * A changed password ends every sign-in of the account, so this browser
 * is signed out too and the citizen signs in with the new password.
 * Neither password is put back into the form, kept in the session or
 * logged.
 */
final class AccountPasswordPage
{
    /** POST /{locale}/account/password */
    public function __invoke(Request $request, AccountSessions $sessions, AccountPassword $passwords): RedirectResponse
    {
        $token = SignedInAccount::token($request, $sessions);
        if ($token === null) {
            return redirect()->route('citizen.sign-in');
        }

        // A password is used as typed (ASVS V6.2.8).
        $current = $request->string('current_password')->toString();
        $new = $request->string('password')->toString();

        $problem = CitizenPassword::problem($new);
        if ($problem !== null) {
            return self::back('password', 'account.create.password_'.$problem);
        }
        if ($current !== '' && hash_equals($current, $new)) {
            return self::back('password', 'account.password.same');
        }

        try {
            $result = $passwords->change($token, $current, $new, app()->getLocale());
        } catch (InvalidAccountField) {
            return self::back('password', 'account.create.password_length');
        }

        if ($result === AccountPassword::CHANGED) {
            // Every sign-in of the account has ended; this browser forgets its own, and the cases it opened.
            $request->session()->forget([SignedInAccount::SESSION, CitizenSignIn::CHALLENGE, OpenTrackedReceipt::SESSION, AccountEmailPage::CONFIRM]);
            $request->session()->regenerate();

            return ClearSiteCache::on(redirect()->route('citizen.sign-in')->with('status', self::text('account.password.changed')));
        }

        return match ($result) {
            AccountPassword::WRONG => self::back('current_password', 'account.password.wrong'),
            AccountPassword::PAUSED => self::back('current_password', 'account.password.paused'),
            default => redirect()->route('citizen.sign-in'),
        };
    }

    private static function back(string $field, string $key): RedirectResponse
    {
        return redirect()->to(route('citizen.account.details').'#password')->withErrors([$field => self::text($key)]);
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
