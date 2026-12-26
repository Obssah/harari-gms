<?php

namespace App\Actions\Messaging;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The number on the bell and on the Notifications menu entry (issue #1175;
 * Q178): the person's unread notification items and system alerts, as the
 * notification centre counts them (ListStaffNotices, ListSystemAlerts),
 * read in their RLS context. The centre lists the newest MAX_ITEMS items,
 * so at most that many items count.
 *
 * Q178 kept the count off because the menu is drawn on every page. This
 * reads two counts only, no rows, and remembers the number for SECONDS per
 * person; marking all as seen forgets it (MarkStaffNoticesSeen). The cache
 * is a convenience: if it cannot be reached, the count is read each time.
 */
final class CountUnreadStaffNotices
{
    public const SECONDS = 60;

    public function handle(StaffUser $user): int
    {
        $key = self::key($user);
        try {
            $cached = Cache::get($key);
        } catch (Throwable) {
            $cached = null;
        }
        if (is_int($cached)) {
            return $cached;
        }

        $count = $this->count($user);
        try {
            Cache::put($key, $count, self::SECONDS);
        } catch (Throwable) {
            // Read again next time.
        }

        return $count;
    }

    /** Drops the remembered number, so the next page shows the new one. */
    public static function forget(StaffUser $user): void
    {
        try {
            Cache::forget(self::key($user));
        } catch (Throwable) {
            // Nothing is remembered when the cache cannot be reached.
        }
    }

    private static function key(StaffUser $user): string
    {
        return 'staff-unread:'.$user->id;
    }

    private function count(StaffUser $user): int
    {
        $day = CarbonImmutable::now('Africa/Addis_Ababa')->format('Y-m-d');

        return StaffContext::run($user->id, fn (): int => (int) DB::scalar(
            "WITH seen AS (
               SELECT coalesce((SELECT r.seen_until FROM access.staff_notice_reads r
                                WHERE r.staff_user_id = access.current_staff_id()), '-infinity') AS seen_at
             )
             SELECT least((SELECT count(*) FROM messaging.staff_notice_items(?::date) n, seen WHERE n.at > seen.seen_at), ?::int)
                  + (SELECT count(*) FROM messaging.staff_system_alerts() a, seen WHERE a.at > seen.seen_at)",
            [$day, ListStaffNotices::MAX_ITEMS],
        ));
    }
}
