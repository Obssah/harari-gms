<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\CitizenCaseActions;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Intake\Submission;
use App\Http\Support\KeptWords;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * POST /{locale}/track/case/{case}/withdraw, .../rate and .../appeal
 * (screens A17, A21, A22; issue #850; Q240): the filer withdraws the case
 * (T19, never appealable, so they confirm it), rates the decision, or
 * lodges the one appeal, with the proof this session holds for that case.
 * The rules are the API's (CitizenCaseActions); the page offers only what
 * citizen.case_choices allows.
 *
 * What the filer wrote is put back into its form when it is not taken.
 */
final class TrackedCaseActions
{
    /** The longest rating comment, as cases.ratings takes it. */
    public const COMMENT_MAX = 2000;

    /** The flash key that says what was done, and to which case. */
    public const DONE = 'citizen_track_done';

    public function withdraw(Request $request, string $case, CitizenCaseActions $actions): RedirectResponse
    {
        return self::act($request, $case, 'withdraw', function (string $proof) use ($request, $case, $actions): string {
            if (! $request->boolean('confirm')) {
                return __('track.withdraw.confirm_needed');
            }
            $actions->withdraw($case, $proof);

            return '';
        });
    }

    public function rate(Request $request, string $case, CitizenCaseActions $actions): RedirectResponse
    {
        return self::act($request, $case, 'rate', function (string $proof) use ($request, $case, $actions): string {
            $score = $request->integer('score');
            $comment = trim($request->string('comment')->toString());
            if ($score < 1 || $score > 5) {
                return __('track.rate.choose');
            }
            if (mb_strlen($comment) > self::COMMENT_MAX) {
                return __('track.message.too_long', ['max' => self::COMMENT_MAX]);
            }

            return $actions->rate($case, $proof, $score, $comment === '' ? null : $comment, $comment === '' ? null : app()->getLocale())
                ? 'appeal_unlocked'
                : '';
        });
    }

    public function appeal(Request $request, string $case, CitizenCaseActions $actions): RedirectResponse
    {
        return self::act($request, $case, 'appeal', function (string $proof) use ($request, $case, $actions): string {
            $code = $request->string('grounds_code')->toString();
            $grounds = trim($request->string('grounds')->toString());
            if (! in_array($code, CitizenCaseActions::APPEAL_GROUNDS, true)) {
                return __('track.appeal.choose');
            }
            if (mb_strlen($grounds) > Submission::DESCRIPTION_MAX) {
                return __('track.message.too_long', ['max' => Submission::DESCRIPTION_MAX]);
            }
            $actions->appeal($case, $proof, $code, $grounds === '' ? null : $grounds, $grounds === '' ? null : app()->getLocale());

            return '';
        });
    }

    /**
     * Runs the action with the case's proof. The closure returns an error
     * for the form, '' when done, or 'appeal_unlocked' after a Poor rating.
     *
     * @param  'withdraw'|'rate'|'appeal'  $form
     * @param  Closure(string): string  $action
     */
    private static function act(Request $request, string $case, string $form, Closure $action): RedirectResponse
    {
        $proof = TrackedSession::proofs($request)[$case] ?? null;
        if ($proof === null) {
            // The page itself sends the filer back to the form once the proofs end.
            KeptWords::flash($request);

            return redirect()->route('citizen.track.case');
        }

        try {
            $outcome = $action($proof);
        } catch (CaseNotFound) {
            return redirect()->route('citizen.track.case');
        } catch (TransitionNotAllowed|TransitionRefused) {
            $outcome = __('track.choice.not_now');
        } catch (InvalidArgumentException) {
            $outcome = __('track.message.invalid');
        }

        $field = $form.'-'.$case;
        $back = redirect()->to(route('citizen.track.case').'#case-'.$case);

        return match ($outcome) {
            '' => $back->with(self::DONE, $field),
            'appeal_unlocked' => $back->with(self::DONE, 'appeal_unlocked-'.$case),
            default => $back->withErrors([$field => $outcome])->withInput($request->only(['score', 'comment', 'grounds_code', 'grounds']) + ['form' => $field]),
        };
    }
}
