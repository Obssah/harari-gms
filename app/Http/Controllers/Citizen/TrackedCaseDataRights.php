<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Audit\SubjectRequests;
use App\Actions\Citizen\DataRightsRequests;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Http\Support\KeptWords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * POST /{locale}/track/case/{case}/data-rights (screen A27b; issue #874;
 * Q252): the filer asks for their data rights about the case, with the
 * proof this session holds for it. The rules are the API's
 * (DataRightsRequests): one or more known rights, what is asked in 10 to
 * 2000 characters, and one open request from the site per case. The DPO
 * handles it on C21 and the reply is due 30 days later.
 *
 * What the filer wrote is put back into the form when it is not taken.
 */
final class TrackedCaseDataRights
{
    /** The flash key that says a request was sent, and for which case. */
    public const SENT = 'citizen_track_data_rights';

    public function __invoke(Request $request, string $case, DataRightsRequests $requests): RedirectResponse
    {
        $proof = TrackedSession::proofs($request)[$case] ?? null;
        if ($proof === null) {
            KeptWords::flash($request);

            return redirect()->route('citizen.track.case');
        }

        $field = 'rights-'.$case;
        $back = redirect()->to(route('citizen.track.case').'#'.$field);

        $rights = [];
        foreach ($request->collect('rights') as $right) {
            if (is_string($right) && in_array($right, SubjectRequests::RIGHTS, true)) {
                $rights[] = $right;
            }
        }
        $rights = array_values(array_unique($rights));
        $summary = trim($request->string('summary')->toString());

        $refill = fn (string $error): RedirectResponse => $back
            ->withErrors([$field => $error])
            ->withInput(['rights' => $rights, 'summary' => $summary, 'form' => $field]);

        if ($rights === []) {
            return $refill(self::text('track.rights.choose'));
        }
        $length = mb_strlen($summary);
        if ($length < DataRightsRequests::SUMMARY_MIN || $length > DataRightsRequests::SUMMARY_MAX) {
            return $refill(self::text('track.rights.length', ['min' => DataRightsRequests::SUMMARY_MIN, 'max' => DataRightsRequests::SUMMARY_MAX]));
        }

        try {
            $requests->request($case, $proof, $rights, $summary);
        } catch (CaseNotFound) {
            return redirect()->route('citizen.track.case');
        } catch (TransitionNotAllowed) {
            return $back->withErrors([$field => self::text('track.rights.open')]);
        } catch (InvalidArgumentException) {
            return $refill(self::text('track.rights.invalid'));
        }

        return $back->with(self::SENT, $case);
    }

    /**
     * @param  array<string, int|string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        $text = __($key, $replace);

        return is_string($text) ? $text : throw new InvalidArgumentException("No text for {$key}.");
    }
}
