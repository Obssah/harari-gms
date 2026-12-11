<?php

namespace App\Actions\Messaging;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * Marks every item of the staff notification centre up to now as seen,
 * for the signed-in person only (issue #172; Q58). The mark never moves
 * back.
 */
final class MarkStaffNoticesSeen
{
    /** @return string the new mark */
    public function handle(StaffUser $user): string
    {
        return StaffContext::run($user->id, fn (): string => (string) DB::scalar('SELECT access.mark_notices_seen()'));
    }
}
