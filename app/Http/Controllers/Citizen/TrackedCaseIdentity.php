<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\CitizenChannels;
use App\Actions\Citizen\SealCaseIdentity;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Intake\ConfidentialIdentity;
use App\Http\Support\KeptWords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * POST /{locale}/track/case/{case}/identity (screen A23 part b; issue
 * #876; Q159, Q253): the filer of an open anonymous case seals their name,
 * and optionally a phone or email for notices, with the proof this
 * session holds. The case becomes confidential, as if filed so; it cannot
 * be made anonymous again, so the filer confirms that first. The values
 * are sealed before anything is stored (SealCaseIdentity). No sign-in.
 *
 * What the filer wrote is put back into the form once, through the
 * session's flash, when it is not taken, as the filing wizard does.
 */
final class TrackedCaseIdentity
{
    /** The flash key that says the name was sealed, and for which case. */
    public const SEALED = 'citizen_track_identity';

    public function __invoke(Request $request, string $case, SealCaseIdentity $seals, CitizenChannels $channels): RedirectResponse
    {
        $proof = TrackedSession::proofs($request)[$case] ?? null;
        if ($proof === null) {
            KeptWords::flash($request);

            return redirect()->route('citizen.track.case');
        }

        $field = 'identity-'.$case;
        $back = redirect()->to(route('citizen.track.case').'#'.$field);

        $name = trim($request->string('name')->toString());
        $represented = trim($request->string('represented')->toString());
        $channel = $request->string('contact_channel')->toString();
        $contact = trim($request->string('contact')->toString());

        $refill = fn (string $error): RedirectResponse => $back
            ->withErrors([$field => $error])
            ->withInput(['name' => $name, 'represented' => $represented, 'contact_channel' => $channel, 'contact' => $contact, 'form' => $field]);

        try {
            $takes = $seals->takes($case, $proof);
        } catch (CaseNotFound) {
            return redirect()->route('citizen.track.case');
        }
        if (! $takes['open']) {
            return $back->withErrors([$field => self::text('track.identity.closed')]);
        }

        if ($name === '') {
            return $refill(self::text('track.identity.name_needed'));
        }
        if ($takes['representative'] && $represented === '') {
            return $refill(self::text('track.identity.represented_needed'));
        }
        if (! $request->boolean('understood')) {
            return $refill(self::text('track.identity.confirm_needed'));
        }

        // No SMS while an administrator has paused it (D16; issue #1108).
        $allowed = $channels->contactChannels();
        if ($contact !== '' && $channel === 'sms' && ! in_array('sms', $allowed, true)) {
            return $refill(self::text('api.sms_off'));
        }

        try {
            $identity = new ConfidentialIdentity(
                name: $name,
                representedPerson: $takes['representative'] ? $represented : null,
                contactChannel: $contact === '' ? null : (in_array($channel, $allowed, true) ? $channel : $allowed[0]),
                contact: $contact === '' ? null : $contact,
            );
        } catch (InvalidArgumentException) {
            return $refill(self::text('api.filing.identity'));
        }

        try {
            $seals->seal($case, $proof, $identity);
        } catch (CaseNotFound) {
            return redirect()->route('citizen.track.case');
        } catch (TransitionNotAllowed) {
            return $back->withErrors([$field => self::text('track.identity.closed')]);
        } catch (InvalidArgumentException) {
            return $refill(self::text('api.filing.identity'));
        }

        return $back->with(self::SEALED, $case);
    }

    private static function text(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : throw new InvalidArgumentException("No text for {$key}.");
    }
}
