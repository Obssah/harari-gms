<?php

namespace App\Actions\Messaging;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The signed-in person's staff alert choice (issue #200; Q68), or null
 * when they get no alerts outside the staff site. The phone is shown only
 * as its last two digits, as in the logs (notifications.md §7).
 */
final class ShowStaffAlerts
{
    /** @return array{channel: string, cadence: string, locale: string, phone_ending: ?string, chosen_at: string}|null */
    public function handle(StaffUser $user): ?array
    {
        return StaffContext::run($user->id, function (): ?array {
            /** @var list<object{channel: string, cadence: string, locale: string, phone_ending: ?string, chosen_at: string}> $rows */
            $rows = DB::select(
                'SELECT channel, cadence, locale, right(phone, 2) AS phone_ending, chosen_at
                 FROM access.staff_alert_choices WHERE staff_user_id = access.current_staff_id()'
            );
            if ($rows === []) {
                return null;
            }

            return [
                'channel' => $rows[0]->channel,
                'cadence' => $rows[0]->cadence,
                'locale' => $rows[0]->locale,
                'phone_ending' => $rows[0]->phone_ending,
                'chosen_at' => $rows[0]->chosen_at,
            ];
        });
    }
}
