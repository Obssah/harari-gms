<?php

namespace App\Actions\Messaging;

use App\Domain\Messaging\StaffNoticeKind;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * The staff notification centre (notifications.md §6; issue #172; Q58):
 * the signed-in person's recent items, newest first, with the unread ones
 * marked. It runs in the staff RLS context, so a case the person cannot
 * see, or is excluded from, never appears.
 *
 * The items come from messaging.staff_notice_items (issue #200), which
 * the staff alerts count too. "A case I hold" is one whose open assignment
 * I accepted (#164). Items are kept for NOTICE_DAYS, except a hold review
 * that is still due and an approval still waiting.
 *
 * Approvals waiting (issue #182) are the Approvals tab's: a resolution
 * proposal with no decision, and an interim reply on a running resolution
 * clock with no extension yet, for supervisors and office heads, never
 * their own. A pending unseal request is one too, for each supervisor or
 * DPO who could still decide it (issue #210; Q73).
 *
 * A translation waiting (issue #212; Q74) is an open request in the
 * translator queue for a language the person translates. As Q66 hides
 * the case from translators, it has no case id and no reference.
 *
 * A report ready (issue #317; Q119) is a built monthly report the person
 * owns or receives and can read now. It has no case id and no reference
 * either.
 *
 * A task given (issue #337; Q129) is an open task, hearing or field visit
 * someone else gave the person; a task due is one of theirs whose day has
 * come, kept while it is open. Neither says what the task is.
 *
 * Help waiting (issue #346; Q133) is an open request from another office
 * to an office the person handles cases in, kept while it is open; like
 * the help inbox it has no case id and no reference. Help replied is a
 * request answered or declined on a case the person sees, for whoever
 * asked it and whoever holds the case. Neither says what was asked.
 */
final class ListStaffNotices
{
    /** As in messaging.staff_notice_items. */
    public const NOTICE_DAYS = 30;

    public const MAX_ITEMS = 100;

    /**
     * @param  DateTimeInterface|null  $today  the local date for hold reviews; today in Addis Ababa by default
     * @return array{seen_until: ?string, unread: int, items: list<array{kind: StaffNoticeKind, case_id: ?string, reference: ?string, at: string, level: ?int, unread: bool}>}
     */
    public function handle(StaffUser $user, ?DateTimeInterface $today = null): array
    {
        $day = ($today ?? CarbonImmutable::now('Africa/Addis_Ababa'))->format('Y-m-d');

        return StaffContext::run($user->id, function () use ($day): array {
            /** @var ?string $seenUntil */
            $seenUntil = DB::scalar('SELECT seen_until FROM access.staff_notice_reads WHERE staff_user_id = access.current_staff_id()');

            /** @var list<object{kind: string, case_id: ?string, reference: ?string, at: string, level: ?int, unread: bool}> $rows */
            $rows = DB::select(
                "SELECT n.kind, n.case_id, n.reference, n.at, n.level,
                        n.at > coalesce((SELECT r.seen_until FROM access.staff_notice_reads r
                                         WHERE r.staff_user_id = access.current_staff_id()), '-infinity') AS unread
                 FROM messaging.staff_notice_items(?::date) n
                 ORDER BY n.at DESC, n.kind, n.case_id
                 LIMIT ?",
                [$day, self::MAX_ITEMS],
            );

            $items = array_map(fn (object $row): array => [
                'kind' => StaffNoticeKind::from($row->kind),
                'case_id' => $row->case_id,
                'reference' => $row->reference,
                'at' => $row->at,
                'level' => $row->level,
                'unread' => $row->unread,
            ], $rows);

            return [
                'seen_until' => $seenUntil,
                'unread' => count(array_filter($items, fn (array $item): bool => $item['unread'])),
                'items' => $items,
            ];
        });
    }
}
