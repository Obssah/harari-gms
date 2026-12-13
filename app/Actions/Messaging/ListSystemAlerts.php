<?php

namespace App\Actions\Messaging;

use App\Domain\Messaging\SystemAlertKind;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The system alerts in the staff notification centre (notifications.md
 * §6; issue #208; Q72), newest first, for the signed-in person's roles:
 * a missing holiday calendar, a shutdown still declared after 7 days,
 * citizen notices failing on a channel, the day's phone codes spent, the
 * nightly exclusion re-check repairing cases (for the DPO), and the sender
 * reaching its cap on contact reads (for administrators and the DPO).
 * They belong to no case and hold no case data.
 *
 * They share the centre's one "seen until" mark (Q58): an alert is
 * unread when its time is after it. The shutdown reminder's time moves
 * on each day, so it is unread again daily.
 */
final class ListSystemAlerts
{
    /**
     * @return array{unread: int, items: list<array{kind: SystemAlertKind, at: string, eth_year: ?int, days: ?int, channel: ?string, tries: ?int, failed: ?int, unread: bool}>}
     */
    public function handle(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{kind: string, at: string, eth_year: ?int, days: ?int, channel: ?string, tries: ?int, failed: ?int, unread: bool}> $rows */
            $rows = DB::select(
                "SELECT a.kind, a.at, a.eth_year, a.days, a.channel, a.tries, a.failed,
                        a.at > coalesce((SELECT r.seen_until FROM access.staff_notice_reads r
                                         WHERE r.staff_user_id = access.current_staff_id()), '-infinity') AS unread
                 FROM messaging.staff_system_alerts() a
                 ORDER BY a.at DESC, a.kind, a.eth_year, a.channel",
            );

            $items = array_map(fn (object $row): array => [
                'kind' => SystemAlertKind::from($row->kind),
                'at' => $row->at,
                'eth_year' => $row->eth_year,
                'days' => $row->days,
                'channel' => $row->channel,
                'tries' => $row->tries,
                'failed' => $row->failed,
                'unread' => $row->unread,
            ], $rows);

            return [
                'unread' => count(array_filter($items, fn (array $item): bool => $item['unread'])),
                'items' => $items,
            ];
        });
    }
}
