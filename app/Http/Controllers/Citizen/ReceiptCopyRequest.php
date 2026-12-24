<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\CitizenChannels;
use App\Actions\Citizen\ReceiptCopies;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Cases\TransitionRefused;
use App\Domain\Messaging\ChannelPaused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * POST /{locale}/file/online/receipt/copy (screen A15; issue #882;
 * notifications.md §5.4; Q141, Q256): one copy of the receipt by SMS or
 * email, to the address given here, while the receipt is shown. The
 * receipt comes from the session, never from the form, and the proof from
 * the session the filing opened. The address is sealed for the sender
 * only (ReceiptCopies) and never kept in the session; the rules (within
 * the hour, never in discreet mode, once) are the database's.
 *
 * What the filer typed is put back into the form once, through the
 * session's flash, when it is not taken. SMS is not offered while an
 * administrator has paused it (D16; issue #1108).
 */
final class ReceiptCopyRequest
{
    public const FIELD = 'copy';

    public function __invoke(Request $request, ReceiptCopies $copies, CitizenChannels $channels): RedirectResponse
    {
        $filed = FilingWizard::filed($request);
        if ($filed === null) {
            return redirect()->route('citizen.filing.how');
        }

        $back = redirect()->to(route('citizen.filing.receipt').'#'.self::FIELD);
        if (isset($filed['copied'])) {
            return $back;
        }

        $channel = $request->string('channel')->toString();
        $contact = trim($request->string('contact')->toString());
        $refill = fn (string $error): RedirectResponse => $back
            ->withErrors([self::FIELD => $error])
            ->withInput(['channel' => $channel, 'contact' => $contact]);

        if (! in_array($channel, $channels->contactChannels(), true)) {
            return $refill(self::text('filing.copy.channel_needed'));
        }
        if ($contact === '') {
            return $refill(self::text('filing.copy.contact_needed'));
        }

        $proof = TrackedSession::proofs($request)[$filed['case_id']] ?? null;
        if ($proof === null) {
            return $back->withErrors([self::FIELD => self::text('filing.copy.not_now')]);
        }

        try {
            $copies->request($filed['case_id'], $proof, $filed['receipt'], $channel, $contact);
        } catch (InvalidArgumentException) {
            return $refill(self::text('filing.copy.contact_'.$channel));
        } catch (TransitionRefused) {
            $request->session()->put(FilingWizard::FILED.'.copied', $channel);

            return $back->withErrors([self::FIELD => self::text('filing.copy.already')]);
        } catch (CaseNotFound|TransitionNotAllowed|ChannelPaused) {
            return $back->withErrors([self::FIELD => self::text('filing.copy.not_now')]);
        }

        $request->session()->put(FilingWizard::FILED.'.copied', $channel);

        return $back;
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
