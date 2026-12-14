<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\NoticeChoices;
use App\Domain\Cases\CaseNotFound;
use App\Http\Support\KeptWords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * POST /{locale}/track/case/{case}/notices (screen A26; issue #872;
 * Q251): the filer chooses how they are told about the case, by SMS or
 * email to the contact sealed with it, and switches discreet mode, with
 * the proof this session holds for that case. The rules are the API's
 * (NoticeChoices). App push belongs to the app and is kept as it is.
 *
 * Discreet mode is sent only when the filer changed it: left alone, it
 * keeps following the case's sensitivity (notifications design §3).
 */
final class TrackedCaseNotices
{
    /** The flash key that says the choices were saved, and for which case. */
    public const SAVED = 'citizen_track_notices';

    /** The channels the web page offers; push is the app's. */
    public const WEB_CHANNELS = ['sms', 'email'];

    public function __invoke(Request $request, string $case, NoticeChoices $choices): RedirectResponse
    {
        $proof = TrackedSession::proofs($request)[$case] ?? null;
        if ($proof === null) {
            KeptWords::flash($request);

            return redirect()->route('citizen.track.case');
        }

        $back = redirect()->to(route('citizen.track.case').'#notices-'.$case);

        $asked = [];
        foreach ($request->collect('channels') as $channel) {
            if (is_string($channel)) {
                $asked[] = $channel;
            }
        }
        $discreet = $request->boolean('discreet');

        try {
            $now = $choices->get($case, $proof);
            $kept = array_values(array_diff($now['channels'], self::WEB_CHANNELS));
            $channels = array_values(array_unique([...array_intersect($asked, self::WEB_CHANNELS), ...$kept]));
            $choices->set($case, $proof, $channels, $discreet === $now['discreet'] ? null : $discreet);
        } catch (CaseNotFound) {
            return redirect()->route('citizen.track.case');
        } catch (InvalidArgumentException) {
            return $back->withErrors(['notices-'.$case => self::text('track.notices.invalid')]);
        }

        return $back->with(self::SAVED, $case);
    }

    private static function text(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : throw new InvalidArgumentException("No text for {$key}.");
    }
}
