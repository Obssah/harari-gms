<?php

namespace App\Actions\Intake;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * Whether the SMS that carries a desk filing's receipt went (C14;
 * ADR-0027, proposed; #566; Q174), so the clerk can tell the citizen.
 * Only the clerk who filed the case gets an answer, for a day; never what
 * the text said. The rule is in intake.desk_receipt_state.
 */
final class DeskReceipts
{
    /** @return 'sending'|'sent'|'not_sent'|null null when no text was queued, or the reader may not know */
    public function state(StaffUser $clerk, string $caseId): ?string
    {
        $state = StaffContext::run($clerk->id, fn (): mixed => DB::scalar('SELECT intake.desk_receipt_state(?::uuid)', [$caseId]));

        return match ($state) {
            'sending', 'sent', 'not_sent' => $state,
            default => null,
        };
    }
}
