<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\RetaliationCheckins;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Intake\Submission;
use App\Http\Support\KeptWords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * POST /{locale}/track/case/{case}/checkins and .../checkins/{after}
 * (screen A24; issue #870; Q124, Q250): after a case closes, its filer
 * chooses to be asked, 30, 90 and 180 days on, whether anyone has treated
 * them badly for complaining, then answers each check-in once it is due,
 * with the proof this session holds for that case. The rules are the
 * API's (RetaliationCheckins). A "yes" opens a follow-up case that only
 * the independent queue sees; the same receipt and PIN open it.
 *
 * What the filer wrote is put back into its form when it is not taken.
 */
final class TrackedCaseCheckins
{
    /** The flash key that says what was done, and to which case. */
    public const DONE = 'citizen_track_checkin';

    public function choose(Request $request, string $case, RetaliationCheckins $checkins): RedirectResponse
    {
        $proof = TrackedSession::proofs($request)[$case] ?? null;
        if ($proof === null) {
            KeptWords::flash($request);

            return redirect()->route('citizen.track.case');
        }

        $back = redirect()->to(route('citizen.track.case').'#checkins-'.$case);

        try {
            $checkins->choose($case, $proof);
        } catch (CaseNotFound) {
            return redirect()->route('citizen.track.case');
        } catch (TransitionNotAllowed) {
            return $back->withErrors(['checkins-'.$case => self::text('track.checkins.not_now')]);
        }

        return $back->with(self::DONE, 'chosen-'.$case);
    }

    public function answer(Request $request, string $case, string $after, RetaliationCheckins $checkins): RedirectResponse
    {
        $proof = TrackedSession::proofs($request)[$case] ?? null;
        if ($proof === null) {
            KeptWords::flash($request);

            return redirect()->route('citizen.track.case');
        }

        $field = 'checkin-'.$case.'-'.$after;
        $back = redirect()->to(route('citizen.track.case').'#checkins-'.$case);
        $refill = fn (string $error): RedirectResponse => $back
            ->withErrors([$field => $error])
            ->withInput($request->only(['answer', 'description']) + ['form' => $field]);

        $answer = $request->string('answer')->toString();
        $description = trim($request->string('description')->toString());
        if (! in_array($answer, RetaliationCheckins::ANSWERS, true)) {
            return $refill(self::text('track.checkins.choose_answer'));
        }
        if ($answer === 'yes' && mb_strlen($description) < RetaliationCheckins::DESCRIPTION_MIN) {
            return $refill(self::text('track.checkins.say_more'));
        }
        if (mb_strlen($description) > Submission::DESCRIPTION_MAX) {
            return $refill(self::text('track.message.too_long', ['max' => Submission::DESCRIPTION_MAX]));
        }

        try {
            $followUp = $checkins->answer(
                $case, $proof, (int) $after, $answer,
                $answer === 'yes' ? $description : null,
                $answer === 'yes' ? app()->getLocale() : null,
            );
        } catch (CaseNotFound) {
            return redirect()->route('citizen.track.case');
        } catch (TransitionNotAllowed|TransitionRefused) {
            return $refill(self::text('track.checkins.not_now'));
        } catch (InvalidArgumentException) {
            return $refill(self::text('track.message.invalid'));
        }

        return $back->with(self::DONE, ($followUp === null ? 'answered-' : 'reported-').$case);
    }

    /** @param  array<string, int|string>  $replace */
    private static function text(string $key, array $replace = []): string
    {
        $text = __($key, $replace);

        return is_string($text) ? $text : throw new InvalidArgumentException("No text for {$key}.");
    }
}
