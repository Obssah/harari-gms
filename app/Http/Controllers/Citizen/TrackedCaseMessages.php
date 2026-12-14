<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\CaseMessages;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Messaging\MessageLimitReached;
use App\Http\Support\KeptWords;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * POST /{locale}/track/case/{case}/message and .../answer (screens A18,
 * A19; issue #848; Q239): the filer writes to the case staff, or answers
 * the office's open question (T8), with the proof this session holds for
 * that case. The rules are the API's (CaseMessages): at most 20 messages
 * a day, none once the case is closed past its reopen window, and an
 * ordinary message never answers a question (Q52).
 *
 * The text is put back into its form when it is not sent; the page then
 * scrolls to the case it was written for.
 */
final class TrackedCaseMessages
{
    /** The largest message, as citizen.post_message takes it. */
    public const MAX = 4000;

    /** The flash key that says which form was sent. */
    public const SENT = 'citizen_track_sent';

    public function message(Request $request, string $case, CaseMessages $messages): RedirectResponse
    {
        return self::send($request, $case, 'message', fn (string $proof, string $body, string $language): string => $messages->post($case, $proof, $body, $language));
    }

    public function answer(Request $request, string $case, CaseMessages $messages): RedirectResponse
    {
        return self::send($request, $case, 'answer', fn (string $proof, string $body, string $language): string => $messages->answer($case, $proof, $body, $language));
    }

    /**
     * @param  'message'|'answer'  $form
     * @param  Closure(string, string, string): string  $send
     */
    private static function send(Request $request, string $case, string $form, Closure $send): RedirectResponse
    {
        $proof = TrackedSession::proofs($request)[$case] ?? null;
        if ($proof === null) {
            // The page itself sends the filer back to the form once the proofs end.
            KeptWords::flash($request);

            return redirect()->route('citizen.track.case');
        }

        $field = $form.'-'.$case;
        $body = $request->string('body')->toString();
        $error = match (true) {
            trim($body) === '' => __('track.message.empty'),
            mb_strlen($body) > self::MAX => __('track.message.too_long', ['max' => self::MAX]),
            default => null,
        };

        if ($error === null) {
            try {
                $send($proof, $body, app()->getLocale());
            } catch (CaseNotFound) {
                return redirect()->route('citizen.track.case');
            } catch (MessageLimitReached) {
                $error = __('track.message.too_many');
            } catch (TransitionNotAllowed|TransitionRefused) {
                // An answer finds no open question once the office closed it or it was answered.
                $error = $form === 'answer' ? __('track.question.closed') : __('track.message.not_now');
            } catch (InvalidArgumentException) {
                $error = __('track.message.invalid');
            }
        }

        $back = redirect()->to(route('citizen.track.case').'#case-'.$case);

        return $error === null
            ? $back->with(self::SENT, $field)
            : $back->withErrors([$field => $error])->withInput([$field => $body]);
    }
}
