<?php

namespace App\Http\Controllers\Citizen;

use App\Actions\Citizen\ProofOfWork;
use App\Actions\Intake\OpenReceipt;
use App\Domain\Intake\ReceiptOutcome;
use App\Domain\Intake\ReceiptPin;
use App\Support\Calendar\EthiopianCalendar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * POST /{locale}/track (screens A16, A16b; issue #846; Q238): opens a
 * receipt with its PIN, as POST /api/v1/receipts/open does, and keeps the
 * 15-minute proofs in the server-side session only, never in the page or
 * a cookie of their own. The session gets a new id once the receipt opens.
 *
 * An unknown receipt and a wrong PIN get the same answer (TM-3.2); a
 * locked receipt says so, and when it can be tried again, as the API's
 * locked_until does (A16b; issue #922). Neither the receipt nor the PIN is put
 * back into the form. The adaptive proof-of-work check counts this form
 * with the API's receipt route, so the web is no way around it.
 */
final class OpenTrackedReceipt
{
    /** The session key that holds the opened receipt's proofs. */
    public const SESSION = 'citizen_track';

    /** The flash key that tells the form to load the proof-of-work script. */
    public const CHECK = 'citizen_track_check';

    public function __invoke(Request $request, OpenReceipt $open, ProofOfWork $proofOfWork, EthiopianCalendar $calendar): RedirectResponse
    {
        /** @var array{receipt: string, pin: string} $input */
        $input = $request->validate([
            'receipt' => ['required', 'string', 'min:17', 'max:40'],
            'pin' => ['required', 'string', 'max:'.ReceiptPin::MAX],
        ]);

        $edgeFlagged = strtolower($request->headers->get('X-Gms-Challenge') ?? '') === 'required';
        if ($proofOfWork->required('receipt', $edgeFlagged) && ! $proofOfWork->accept($request->string('altcha')->toString() ?: null)) {
            return self::back('pin', __('track.check_needed'))->with(self::CHECK, true);
        }

        $result = $open->handle($input['receipt'], $input['pin']);

        return match ($result->outcome) {
            ReceiptOutcome::Opened => $this->opened($request, $result->proofs, $result->expiresAt?->getTimestamp() ?? 0, $result->failedSinceOpen),
            ReceiptOutcome::Mistyped => self::back('receipt', __('api.receipt.mistyped')),
            ReceiptOutcome::Locked => self::back('pin', $result->lockedUntil === null
                ? __('api.receipt.locked')
                : __('track.locked_until', ['at' => $calendar->format($result->lockedUntil, withTime: true)]))
                ->with('citizen_track_locked', true),
            ReceiptOutcome::Refused => self::back('pin', __('api.receipt.refused')),
        };
    }

    /** @param array<string, string> $proofs */
    private function opened(Request $request, array $proofs, int $expiresAt, int $failedSinceOpen): RedirectResponse
    {
        $request->session()->regenerate();
        $request->session()->put(self::SESSION, [
            'proofs' => $proofs,
            'expires_at' => $expiresAt,
            'failed_since_open' => $failedSinceOpen,
        ]);

        return redirect()->route('citizen.track.case');
    }

    private static function back(string $field, string $message): RedirectResponse
    {
        return redirect()->route('citizen.track')->withErrors([$field => $message]);
    }
}
