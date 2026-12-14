<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\FaydaSignIn;
use App\Domain\Identity\FaydaSignInFailed;
use App\Domain\Identity\FaydaUnavailable;
use App\Support\Locale\Locales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * Sign in with Fayda on the citizen site (screen A05; issue #888; Q152,
 * Q153, Q259), as the app does on /api/v1 (FaydaSignIn):
 *
 * - POST /{locale}/sign-in/fayda makes the flow, with the name choice, and
 *   keeps it sealed in the server-side session only;
 * - GET /{locale}/sign-in/fayda says the citizen is leaving for the Fayda
 *   site and links to it. A plain link, because the site's policy lets a
 *   form send only to this site (form-action 'self');
 * - GET /fayda/return is where eSignet sends the citizen back, outside the
 *   language prefix because eSignet needs one exact address. It takes the
 *   flow from the session, never from the address, so a code meant for
 *   another browser signs no one in here.
 *
 * When Fayda is not set up or does not answer, the citizen is sent to the
 * phone sign-in with a message (ASVS V16.5.2; issue #840).
 */
final class CitizenFaydaSignIn
{
    /** The session key for the flow while the citizen is on the Fayda site. */
    public const FLOW = 'citizen_fayda';

    /** POST /{locale}/sign-in/fayda: make the flow. */
    public function start(Request $request, FaydaSignIn $signIn, AccountSessions $sessions): RedirectResponse
    {
        if (SignedInAccount::token($request, $sessions) !== null) {
            return redirect()->route('citizen.account');
        }

        try {
            $start = $signIn->start($request->boolean('use_verified_name'), app()->getLocale(), web: true);
        } catch (FaydaUnavailable) {
            return redirect()->route('citizen.sign-in')->withErrors(['fayda' => self::text('api.sign_in.fayda_unavailable')]);
        }

        $request->session()->put(self::FLOW, [
            'flow' => $start->flow,
            'url' => $start->authorizationUrl,
            'locale' => app()->getLocale(),
            'until' => $start->expiresAt->getTimestamp(),
        ]);

        return redirect()->route('citizen.sign-in.fayda');
    }

    /** GET /{locale}/sign-in/fayda: the way to the Fayda site while the flow lasts. */
    public function leave(Request $request): Response|RedirectResponse
    {
        $held = self::held($request);
        if ($held === null) {
            return redirect()->route('citizen.sign-in');
        }

        return response()->view('citizen.account.fayda', ['url' => $held['url']]);
    }

    /** GET /fayda/return: eSignet sends the citizen back here with a code, or an error. */
    public function back(Request $request, FaydaSignIn $signIn): RedirectResponse
    {
        $held = self::held($request);
        $request->session()->forget(self::FLOW);

        $locale = $held['locale'] ?? Locales::default();
        app()->setLocale($locale);
        $signInPage = route('citizen.sign-in', ['locale' => $locale]);

        if ($held === null) {
            return redirect()->to($signInPage)->withErrors(['fayda' => self::text('api.sign_in.fayda_failed')]);
        }
        if ($request->has('error')) {
            return redirect()->to($signInPage)->withErrors(['fayda' => self::text('account.fayda.cancelled')]);
        }

        $code = $request->query('code');
        $state = $request->query('state');
        if (! is_string($code) || $code === '' || mb_strlen($code) > 2048 || ! is_string($state) || $state === '' || mb_strlen($state) > 256) {
            return redirect()->to($signInPage)->withErrors(['fayda' => self::text('api.sign_in.fayda_failed')]);
        }

        try {
            $session = $signIn->finish($held['flow'], $code, $state);
        } catch (FaydaUnavailable) {
            return redirect()->to($signInPage)->withErrors(['fayda' => self::text('api.sign_in.fayda_unavailable')]);
        } catch (FaydaSignInFailed) {
            return redirect()->to($signInPage)->withErrors(['fayda' => self::text('api.sign_in.fayda_failed')]);
        }

        $request->session()->forget(CitizenSignIn::CHALLENGE);
        $request->session()->regenerate();
        $request->session()->put(SignedInAccount::SESSION, ['token' => $session->token, 'expires_at' => $session->expiresAt->getTimestamp()]);

        return redirect()->route('citizen.account', ['locale' => $locale]);
    }

    /** @return array{flow: string, url: string, locale: string, until: int}|null */
    private static function held(Request $request): ?array
    {
        /** @var array{flow: string, url: string, locale: string, until: int}|null $held */
        $held = $request->session()->get(self::FLOW);
        if ($held === null || $held['until'] <= now()->getTimestamp() || ! in_array($held['locale'], Locales::all(), true)) {
            return null;
        }

        return $held;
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
