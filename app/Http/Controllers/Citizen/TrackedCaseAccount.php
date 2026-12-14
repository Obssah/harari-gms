<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\AddIdentity;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Identity\NotSignedIn;
use App\Http\Support\KeptWords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * POST /{locale}/track/case/{case}/account (screen A23; issue #892; Q158,
 * Q261): a signed-in citizen puts an open anonymous case they opened with
 * its receipt and PIN under their account, as the app does on
 * /api/v1/account/cases/{caseId}/identity. The case becomes identified,
 * shows in My grievances, and the officers on it see the account's phone
 * number and name (Q150). One-way, so the citizen confirms it first.
 *
 * Only this session's sign-in and the proof this session holds are used.
 */
final class TrackedCaseAccount
{
    /** The flash key that says the case was put under the account, and which. */
    public const ADDED = 'citizen_track_account';

    public function __invoke(Request $request, string $case, AccountSessions $sessions, AddIdentity $identities): RedirectResponse
    {
        $proof = TrackedSession::proofs($request)[$case] ?? null;
        if ($proof === null) {
            KeptWords::flash($request);

            return redirect()->route('citizen.track.case');
        }

        $token = SignedInAccount::token($request, $sessions);
        if ($token === null) {
            return redirect()->route('citizen.sign-in');
        }

        $field = 'identity-'.$case;
        $back = redirect()->to(route('citizen.track.case').'#'.$field);
        if (! $request->boolean('understood')) {
            return $back->withErrors([$field => self::text('track.identity.confirm_needed')])->withInput(['form' => $field.'-account']);
        }

        try {
            $identities->add($token, $case, $proof);
        } catch (NotSignedIn) {
            return redirect()->route('citizen.sign-in');
        } catch (CaseNotFound) {
            return redirect()->route('citizen.track.case');
        } catch (TransitionNotAllowed) {
            return $back->withErrors([$field => self::text('track.identity.closed')]);
        }

        return $back->with(self::ADDED, $case);
    }

    private static function text(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : throw new InvalidArgumentException("No text for {$key}.");
    }
}
