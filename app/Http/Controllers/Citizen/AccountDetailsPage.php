<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\AccountEmail;
use App\Actions\Citizen\AccountName;
use App\Actions\Citizen\AccountPassword;
use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\CitizenChannels;
use App\Domain\Identity\AccountSessionRow;
use App\Domain\Identity\NotSignedIn;
use App\Support\Calendar\EthiopianCalendar;
use App\Support\Letters\LetterComposer;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/**
 * The signed-in citizen's account on the citizen site (screens A25, A26;
 * issue #890; Q151, Q147, Q260), as /api/v1/account does for the app:
 *
 * - the name on the account, which the officers assigned to a grievance
 *   filed under it see (Q150), to set, change or clear;
 * - the account's email address with its name part hidden, whether it is
 *   confirmed, and a button to send the code that confirms it (ADR-0046;
 *   issue #1135); a form to give the account another address, or none,
 *   and one to change its password (issue #1139);
 * - the account's live sign-ins, this browser's marked, each other one
 *   with a button to end it, for a phone that was lost or shared.
 *
 * Only this session's token is used; the page never shows a token or a
 * phone number.
 */
final class AccountDetailsPage
{
    /** The longest name, as on the API. */
    public const NAME_MAX = 100;

    /** GET /{locale}/account/details */
    public function __invoke(Request $request, AccountSessions $sessions, AccountName $names, AccountEmail $emails, AccountPassword $passwords, CitizenChannels $channels, LetterComposer $composer): Response|RedirectResponse
    {
        $token = SignedInAccount::token($request, $sessions);
        if ($token === null) {
            return redirect()->route('citizen.sign-in');
        }

        try {
            $name = $names->show($token);
            $email = $emails->show($token);
            $hasPassword = $passwords->has($token);
        } catch (NotSignedIn) {
            return redirect()->route('citizen.sign-in');
        }

        $locale = app()->getLocale();
        $day = fn (DateTimeImmutable $at): string => $composer->day($at->setTimezone(new DateTimeZone(EthiopianCalendar::timezone()))->format('Y-m-d'), $locale);

        return response()->view('citizen.account.details', [
            'name' => $name,
            'email' => $email['email'] === null ? null : AccountEmailPage::masked($email['email']),
            'emailConfirmed' => $email['confirmed'],
            'emailOpen' => $channels->emailOpen(),
            'hasPassword' => $hasPassword,
            'signIns' => array_map(fn (AccountSessionRow $row): array => [
                'id' => $row->sessionId,
                'started' => $day($row->createdAt),
                'used' => $day($row->lastUsedAt),
                'ends' => $day($row->expiresAt),
                'current' => $row->current,
            ], $sessions->list($token)),
        ]);
    }

    /** POST /{locale}/account/name: set the name, or clear it. */
    public function name(Request $request, AccountSessions $sessions, AccountName $names): RedirectResponse
    {
        $token = SignedInAccount::token($request, $sessions);
        if ($token === null) {
            return redirect()->route('citizen.sign-in');
        }

        $name = $request->boolean('clear') ? '' : trim($request->string('name')->toString());
        if (mb_strlen($name) > self::NAME_MAX || ($name !== '' && preg_match('/^[^\p{C}]+$/u', $name) !== 1)) {
            return redirect()->to(route('citizen.account.details').'#name')
                ->withErrors(['name' => self::text('account.details.name_invalid')])->withInput(['name' => mb_substr($name, 0, self::NAME_MAX)]);
        }

        try {
            $names->set($token, $name === '' ? null : $name);
        } catch (NotSignedIn) {
            return redirect()->route('citizen.sign-in');
        }

        return redirect()->to(route('citizen.account.details').'#name')
            ->with('status', self::text($name === '' ? 'account.details.name_cleared' : 'account.details.name_saved'));
    }

    /** POST /{locale}/account/sign-ins/{signIn}/end: end another sign-in of the account. */
    public function end(Request $request, string $signIn, AccountSessions $sessions): RedirectResponse
    {
        $token = SignedInAccount::token($request, $sessions);
        if ($token === null) {
            return redirect()->route('citizen.sign-in');
        }

        // This browser's own sign-in ends with "Sign out", which also forgets the cases it opened.
        foreach ($sessions->list($token) as $row) {
            if ($row->sessionId === $signIn && $row->current) {
                return redirect()->to(route('citizen.account.details').'#sign-ins');
            }
        }

        $ended = $sessions->end($token, $signIn);

        return redirect()->to(route('citizen.account.details').'#sign-ins')
            ->with('status', self::text($ended ? 'account.details.ended' : 'account.details.not_found'));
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
