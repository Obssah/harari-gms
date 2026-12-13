<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Intake\ReceiptSheet;
use App\Domain\Intake\ReceiptCode;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/v1/receipts/sheet (operation makeReceiptSheet; screen A15;
 * threat model §6.1 control 6a; issue #723; Q201): the receipt, and the
 * notice tag when given, as a PDF to save or print, in the request's
 * language.
 *
 * It looks nothing up, so a known and an unknown receipt get the same kind
 * of sheet (TM-3.2), and it holds nothing about the case. A mistyped
 * receipt is refused as when opening one. The answer carries the receipt,
 * so it is never stored by a cache, and the receipt is sent in the body,
 * never in the address, so no access log keeps it.
 */
final class ReceiptSheetController
{
    public function __invoke(Request $request, ReceiptSheet $sheet): Response
    {
        /** @var array{receipt: string, notice_tag?: ?string} $input */
        $input = $request->validate([
            'receipt' => ['required', 'string', 'min:17', 'max:40'],
            'notice_tag' => ['nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{4}$/D'],
        ]);

        $receipt = ReceiptCode::fromInput($input['receipt']);
        if ($receipt === null) {
            throw ValidationException::withMessages(['receipt' => [__('api.receipt.mistyped')]]);
        }

        $response = response($sheet->pdf($receipt, $input['notice_tag'] ?? null, app()->getLocale()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="receipt.pdf"',
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
