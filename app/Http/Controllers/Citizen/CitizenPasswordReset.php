<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\CitizenChannels;
use App\Actions\Citizen\PasswordReset;
use App\Actions\Citizen\ProofOfWork;
use App\Domain\Identity\InvalidAccountField;
use App\Domain\Intake\ContactAddress;
use App\Domain\Messaging\ChannelPaused;
use App\Rules\CitizenPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * A forgotten password on the citizen site (ADR-0046; issue #1135; threat
 * model §16): a code sent to the account's confirmed email address, then
 * a new password. There is no reset by SMS until SMS is connected.
 *
 * The first form asks for the account's mobile number only, never its
 * address (ADR-0050; issue #1254), and answers the same for every number:
 * the visitor is always taken to the code form, whether or not a code was
 * sent, so the page does not tell who has an account. It is held to the
 * sign-in limit and counts towards its proof-of-work check.
 *
 * The session holds only the mail's id and when its code ends. The
 * number, the address, the code and the password are never put back into
 * a form, kept in the session or logged.
 */
final class CitizenPasswordReset
{
    /** The session key that holds the open reset: the mail's id and when its code ends. */
    public const RESET = 'citizen_password_reset';

    /** The flash key that tells the first form to load the proof-of-work script. */
    public const CHECK = 'citizen_password_reset_check';

    /** How long a code may be typed (seconds), as the database says. */
    public const CODE_SECONDS = 900;

    /** GET /{locale}/forgot-password: the form, or My grievances once signed in. */
    public function form(Request $request, AccountSessions $sessions, CitizenChannels $channels): Response|RedirectResponse
    {
        if (SignedInAccount::token($request, $sessions) !== null) {
            return redirect()->route('citizen.account');
        }

        return response()->view('citizen.account.forgot', [
            'emailOpen' => $channels->emailOpen(),
            'checkNeeded' => $request->session()->get(self::CHECK) === true,
        ]);
    }

    /** POST /{locale}/forgot-password: a code to the account's confirmed address, if there is one. */
    public function start(Request $request, PasswordReset $reset, ProofOfWork $proofOfWork): RedirectResponse
    {
        $phone = trim($request->string('phone')->toString());
        if ($phone === '' || mb_strlen($phone) > 32) {
            return self::backToForm('account.forgot.login_needed');
        }
        // Only the format is checked here, before anything is looked up, so the answer still tells nothing of accounts.
        if (! ContactAddress::isMobile($phone)) {
            return self::backToForm('account.phone.invalid');
        }

        $edgeFlagged = strtolower($request->headers->get('X-Gms-Challenge') ?? '') === 'required';
        if ($proofOfWork->required('sign-in', $edgeFlagged) && ! $proofOfWork->accept($request->string('altcha')->toString() ?: null)) {
            return self::backToForm('account.sign_in.check_needed')->with(self::CHECK, true);
        }

        try {
            $mail = $reset->start($phone, app()->getLocale());
        } catch (ChannelPaused) {
            // The form's page says so itself while email is paused.
            return redirect()->route('citizen.password.forgot');
        }

        $request->session()->put(self::RESET, ['id' => $mail, 'until' => now()->addSeconds(self::CODE_SECONDS)->getTimestamp()]);

        return redirect()->route('citizen.password.code');
    }

    /** GET /{locale}/forgot-password/code: the code and the new password, while the reset lasts. */
    public function code(Request $request): Response|RedirectResponse
    {
        if (self::open($request) === null) {
            return redirect()->route('citizen.password.forgot');
        }

        return response()->view('citizen.account.reset');
    }

    /** POST /{locale}/forgot-password/code: the right code sets the new password and ends every sign-in. */
    public function finish(Request $request, PasswordReset $reset): RedirectResponse
    {
        $mail = self::open($request);
        if ($mail === null) {
            return self::backToForm('account.reset.ended');
        }

        // A password is used as typed (ASVS V6.2.8).
        $password = $request->string('password')->toString();
        $problem = CitizenPassword::problem($password);
        if ($problem !== null) {
            return self::backToCode('password', 'account.create.password_'.$problem);
        }

        try {
            $done = $reset->finish($mail, $request->string('code')->toString(), $password);
        } catch (InvalidAccountField) {
            return self::backToCode('password', 'account.create.password_length');
        } catch (InvalidArgumentException) {
            return self::backToCode('code', 'api.sign_in.code');
        }

        if (! $done) {
            return self::backToCode('code', 'account.reset.wrong');
        }

        $request->session()->forget(self::RESET);
        $request->session()->regenerate();

        return redirect()->route('citizen.sign-in')->with('status', self::text('account.reset.done'));
    }

    /** The mail of the open reset, or null once its time is over. */
    private static function open(Request $request): ?string
    {
        /** @var array{id: string, until: int}|null $held */
        $held = $request->session()->get(self::RESET);
        if ($held === null || $held['until'] <= now()->getTimestamp()) {
            $request->session()->forget(self::RESET);

            return null;
        }

        return $held['id'];
    }

    private static function backToForm(string $key): RedirectResponse
    {
        return redirect()->route('citizen.password.forgot')->withErrors(['login' => self::text($key)]);
    }

    private static function backToCode(string $field, string $key): RedirectResponse
    {
        return redirect()->route('citizen.password.code')->withErrors([$field => self::text($key)]);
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
