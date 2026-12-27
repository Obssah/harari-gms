<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\CitizenChannels;
use App\Actions\Citizen\FaydaSignIn;
use App\Actions\Citizen\PasswordSignIn;
use App\Actions\Citizen\PhoneSignIn;
use App\Actions\Citizen\ProofOfWork;
use App\Domain\Identity\OtpCodeEnded;
use App\Domain\Identity\OtpLimitReached;
use App\Domain\Intake\ContactAddress;
use App\Domain\Messaging\ChannelPaused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * Sign in with a phone code on the citizen site (screen A05; issue #884;
 * Q145, Q147, Q257), as /api/v1/sign-in/phone does: any Ethiopian mobile
 * number may ask for a code, so the answer never says whether an account
 * exists. The challenge, and then the session token, stay in the
 * server-side session; the session gets a new id once signed in. The
 * number is never put back into the form or kept in the session. The
 * adaptive proof-of-work check counts this form with the API's sign-in
 * route, so the web is no way around it. While an administrator has
 * paused SMS the page offers no phone form and a code is refused (D16;
 * issue #1108).
 */
final class CitizenSignIn
{
    /** The session key that holds the open challenge and when it ends. */
    public const CHALLENGE = 'citizen_sign_in';

    /** The flash key that tells a form to load the proof-of-work script: true for the code form, 'password' for the password form. */
    public const CHECK = 'citizen_sign_in_check';

    /** The flash key that says someone typed wrong codes before the right one. */
    public const WARN = 'citizen_sign_in_warn';

    /** How long a code may be typed (seconds), as the API says. */
    public const CODE_SECONDS = 300;

    /** GET /{locale}/sign-in: the password form (and the code form while SMS is open), or My grievances once signed in. */
    public function phone(Request $request, AccountSessions $sessions, FaydaSignIn $fayda, CitizenChannels $channels): Response|RedirectResponse
    {
        if (SignedInAccount::token($request, $sessions) !== null) {
            return redirect()->route('citizen.account');
        }

        return response()->view('citizen.account.sign-in', [
            'step' => 'phone',
            'checkNeeded' => $request->session()->get(self::CHECK) === true,
            'passwordCheck' => $request->session()->get(self::CHECK) === 'password',
            'faydaOffered' => $fayda->offered(web: true),
            'smsOpen' => $channels->smsOpen(),
        ]);
    }

    /** POST /{locale}/sign-in: a code by SMS to the number. */
    public function start(Request $request, PhoneSignIn $signIn, ProofOfWork $proofOfWork): RedirectResponse
    {
        $phone = trim($request->string('phone')->toString());
        if ($phone === '' || mb_strlen($phone) > 32) {
            return self::backToPhone(self::text('account.sign_in.phone_needed'));
        }

        $edgeFlagged = strtolower($request->headers->get('X-Gms-Challenge') ?? '') === 'required';
        if ($proofOfWork->required('sign-in', $edgeFlagged) && ! $proofOfWork->accept($request->string('altcha')->toString() ?: null)) {
            return self::backToPhone(self::text('account.sign_in.check_needed'))->with(self::CHECK, true);
        }

        try {
            $challenge = $signIn->start($phone, app()->getLocale());
        } catch (InvalidArgumentException) {
            return self::backToPhone(self::text('account.phone.invalid'));
        } catch (OtpLimitReached) {
            return self::backToPhone(self::text('api.sign_in.limit'));
        } catch (ChannelPaused) {
            return self::backToPhone(self::text('account.sign_in.sms_off'));
        }

        $request->session()->put(self::CHALLENGE, ['id' => $challenge, 'until' => now()->addSeconds(self::CODE_SECONDS)->getTimestamp()]);

        return redirect()->route('citizen.sign-in.code');
    }

    /**
     * POST /{locale}/sign-in/password: the account's Ethiopian mobile
     * number and its password (ADR-0046; issue #1118). The number is the
     * only name a citizen signs in with; an email address is refused as
     * any other text that is not a mobile number is, before anything is
     * looked up (ADR-0050; issue #1254). One answer for an unknown
     * account, a wrong password and an account paused after 5 wrong
     * tries. Nothing typed is put back into the form.
     */
    public function password(Request $request, PasswordSignIn $signIn, ProofOfWork $proofOfWork): RedirectResponse
    {
        $phone = trim($request->string('phone')->toString());
        // A password is used as typed (ASVS V6.2.8).
        $password = $request->string('password')->toString();
        if ($phone === '' || mb_strlen($phone) > 32 || $password === '') {
            return self::backToPassword(self::text('account.sign_in.login_needed'));
        }
        if (! ContactAddress::isMobile($phone)) {
            return self::backToPassword(self::text('account.phone.invalid'));
        }

        $edgeFlagged = strtolower($request->headers->get('X-Gms-Challenge') ?? '') === 'required';
        if ($proofOfWork->required('sign-in', $edgeFlagged) && ! $proofOfWork->accept($request->string('altcha')->toString() ?: null)) {
            return self::backToPassword(self::text('account.sign_in.check_needed'))->with(self::CHECK, 'password');
        }

        $session = $signIn->signIn($phone, $password);
        if ($session === null) {
            return self::backToPassword(self::text('account.sign_in.wrong_password'));
        }

        $request->session()->forget(self::CHALLENGE);
        $request->session()->regenerate();
        $request->session()->put(SignedInAccount::SESSION, ['token' => $session->token, 'expires_at' => $session->expiresAt->getTimestamp()]);

        return redirect()->route('citizen.account')->with(self::WARN, $session->failedTries > 0);
    }

    /** GET /{locale}/sign-in/code: the code form while the challenge lasts. */
    public function code(Request $request): Response|RedirectResponse
    {
        if (self::challenge($request) === null) {
            return redirect()->route('citizen.sign-in');
        }

        return response()->view('citizen.account.sign-in', ['step' => 'code', 'checkNeeded' => false, 'passwordCheck' => false]);
    }

    /** POST /{locale}/sign-in/code: the code; a right one signs in. */
    public function verify(Request $request, PhoneSignIn $signIn): RedirectResponse
    {
        $challenge = self::challenge($request);
        if ($challenge === null) {
            return self::backToPhone(self::text('api.sign_in.code_ended'));
        }

        try {
            $session = $signIn->verify($challenge, $request->string('code')->toString());
        } catch (InvalidArgumentException) {
            return redirect()->route('citizen.sign-in.code')->withErrors(['code' => self::text('api.sign_in.code')]);
        } catch (OtpCodeEnded) {
            $request->session()->forget(self::CHALLENGE);

            return self::backToPhone(self::text('api.sign_in.code_ended'));
        }

        if ($session === null) {
            return redirect()->route('citizen.sign-in.code')->withErrors(['code' => self::text('api.sign_in.wrong_code')]);
        }

        $request->session()->forget(self::CHALLENGE);
        $request->session()->regenerate();
        $request->session()->put(SignedInAccount::SESSION, ['token' => $session->token, 'expires_at' => $session->expiresAt->getTimestamp()]);

        return redirect()->route('citizen.account')->with(self::WARN, $session->failedTries > 0);
    }

    /** POST /{locale}/sign-out: ends this sign-in, and forgets the cases it opened. */
    public function signOut(Request $request, AccountSessions $sessions): RedirectResponse
    {
        /** @var array{token?: string}|null $held */
        $held = $request->session()->get(SignedInAccount::SESSION);
        $sessions->signOut($held['token'] ?? null);
        $request->session()->forget([SignedInAccount::SESSION, self::CHALLENGE, OpenTrackedReceipt::SESSION]);
        $request->session()->regenerate();

        // The browser drops its cache too (ClearSiteCache; issue #1040).
        return ClearSiteCache::on(redirect()->route('citizen.sign-in')->with('status', self::text('account.signed_out')));
    }

    private static function challenge(Request $request): ?string
    {
        /** @var array{id: string, until: int}|null $held */
        $held = $request->session()->get(self::CHALLENGE);
        if ($held === null || $held['until'] <= now()->getTimestamp()) {
            $request->session()->forget(self::CHALLENGE);

            return null;
        }

        return $held['id'];
    }

    private static function backToPassword(string $message): RedirectResponse
    {
        return redirect()->route('citizen.sign-in')->withErrors(['login' => $message]);
    }

    private static function backToPhone(string $message): RedirectResponse
    {
        return redirect()->route('citizen.sign-in')->withErrors(['phone' => $message]);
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
