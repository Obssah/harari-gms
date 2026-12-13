<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Intake\OpenReceipt;
use App\Domain\Intake\ReceiptOutcome;
use App\Domain\Intake\ReceiptPin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/v1/receipts/open (operation openReceipt; issue #110): the
 * cases of a receipt, with a 15-minute proof for each. An unknown receipt
 * and a wrong PIN get the same answer (TM-3.2); a mistyped receipt is
 * refused before any lookup. An opening says how many wrong PINs were
 * tried since the last one, with a warning when there were any (TM-3.3).
 */
final class OpenReceiptController
{
    public function __invoke(Request $request, OpenReceipt $open): JsonResponse
    {
        /** @var array{receipt: string, pin: string} $input */
        $input = $request->validate([
            'receipt' => ['required', 'string', 'min:17', 'max:40'],
            'pin' => ['required', 'string', 'max:'.ReceiptPin::MAX],
        ]);

        $result = $open->handle($input['receipt'], $input['pin']);

        return match ($result->outcome) {
            ReceiptOutcome::Opened => NoStore::json([
                'cases' => array_map(
                    fn (string $caseId, string $proof): array => ['case_id' => $caseId, 'proof' => $proof],
                    array_keys($result->proofs),
                    array_values($result->proofs),
                ),
                'proof_expires_at' => $result->expiresAt?->format(DATE_RFC3339),
                'failed_since_last_open' => $result->failedSinceOpen,
                'warning' => $result->failedSinceOpen > 0 ? __('api.receipt.failed_since_open') : null,
            ]),
            ReceiptOutcome::Mistyped => throw ValidationException::withMessages(['receipt' => [__('api.receipt.mistyped')]]),
            ReceiptOutcome::Locked => NoStore::json([
                'message' => __('api.receipt.locked'),
                'locked_until' => $result->lockedUntil?->format(DATE_RFC3339),
            ], 423),
            ReceiptOutcome::Refused => NoStore::json(['message' => __('api.receipt.refused')], 401),
        };
    }
}
