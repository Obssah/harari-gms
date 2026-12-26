<?php

namespace App\Actions\Cases;

use App\Domain\Cases\CaseQueue;
use App\Domain\Cases\QueueNotAllowed;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * One queue tab of the staff console (screen C03; staff-console-map.md
 * §4; issue #166). It runs in the staff RLS context, so a case the person
 * cannot see, or is excluded from, never appears. The longest-waiting
 * case comes first.
 *
 * RLS already limits normal cases to the person's scope (a regional scope,
 * or one covering the lead office), so "my unit" needs no filter of its
 * own. "Me" is the signed-in person of the RLS context
 * (access.current_staff_id()). Each row names its lead office, for the
 * C03 page (issue #454).
 *
 * As the prototype's C03 (issue #1207), each row also has when the case
 * was received, its category id, woreda, channel and language, and its
 * flags: urgent, senior official (the independent queue's sensitivity) and
 * assisted (filed at a desk or on paper). The deadline is read for one
 * page at a time (ListQueueDeadlines).
 */
final class ListQueue
{
    private const MINE = 'EXISTS (SELECT 1 FROM cases.assignments a
        WHERE a.case_id = c.id AND a.ended_at IS NULL AND a.officer_id = access.current_staff_id())';

    /**
     * @param  DateTimeInterface|null  $today  the local date for review dates; today in Addis Ababa by default
     * @return list<array{id: string, reference: string, state: string, lead_office_id: ?string, lead_office_name: ?string, escalation_level: int, since: string, received_at: string, category_id: ?string, woreda_name: ?string, channel: ?string, locale: ?string, is_urgent: bool, senior_official: bool, assisted: bool}>
     *
     * @throws QueueNotAllowed
     */
    public function handle(StaffUser $user, CaseQueue $queue, ?DateTimeInterface $today = null): array
    {
        $day = ($today ?? CarbonImmutable::now('Africa/Addis_Ababa'))->format('Y-m-d');

        return StaffContext::run($user->id, function () use ($queue, $day): array {
            if (DB::scalar('SELECT sla.staff_acts_as(?::text[])', ['{'.implode(',', $queue->roles()).'}']) === null) {
                throw new QueueNotAllowed("The {$queue->value} queue is not for this person.");
            }

            /** @var list<object{id: string, reference: string, state: string, lead_office_id: ?string, lead_office_name: ?string, escalation_level: int, since: string, received_at: string, category_id: ?string, woreda_name: ?string, channel: ?string, locale: ?string, is_urgent: ?bool, sensitivity: string}> $rows */
            $rows = DB::select(
                'SELECT c.id, c.reference, c.state, c.lead_office_id, o.name AS lead_office_name, c.escalation_level, c.state_changed_at AS since,
                        c.created_at AS received_at, c.category_id, w.name AS woreda_name, c.channel, c.locale, c.is_urgent, c.sensitivity
                 FROM cases.cases c
                 LEFT JOIN directory.offices o ON o.id = c.lead_office_id
                 LEFT JOIN directory.woredas w ON w.id = c.woreda_id
                 WHERE ('.self::filter($queue).')
                 ORDER BY c.state_changed_at, c.id',
                $queue === CaseQueue::OnHoldReviewDue ? [$day] : [],
            );

            return array_map(fn (object $row): array => [
                'id' => $row->id,
                'reference' => $row->reference,
                'state' => $row->state,
                'lead_office_id' => $row->lead_office_id,
                'lead_office_name' => $row->lead_office_name,
                'escalation_level' => $row->escalation_level,
                'since' => $row->since,
                'received_at' => $row->received_at,
                'category_id' => $row->category_id,
                'woreda_name' => $row->woreda_name,
                'channel' => $row->channel,
                'locale' => $row->locale,
                'is_urgent' => $row->is_urgent === true,
                'senior_official' => $row->sensitivity === 'senior_official',
                'assisted' => in_array($row->channel, ['assisted', 'paper'], true),
            ], $rows);
        });
    }

    private static function filter(CaseQueue $queue): string
    {
        return match ($queue) {
            CaseQueue::Triage => "c.state IN ('registered', 'triage')",
            CaseQueue::MyCases => "c.state <> 'closed' AND ".self::MINE,
            CaseQueue::NotAccepted => "c.state = 'assigned'
                AND EXISTS (SELECT 1 FROM cases.assignments a WHERE a.case_id = c.id AND a.ended_at IS NULL AND a.officer_id IS NULL)",
            CaseQueue::AwaitingCitizen => "c.state = 'awaiting_citizen'",
            // A hold is open exactly while the case is on hold (#154).
            CaseQueue::OnHoldReviewDue => 'EXISTS (SELECT 1 FROM cases.holds h
                WHERE h.case_id = c.id AND h.ended_at IS NULL AND h.review_on <= ?::date)',
            CaseQueue::AtRiskOrBreached => "sla.case_health(c.id) IN ('at_risk', 'breached')",
            // Alerts at L1 or above since the case's last reset (SLA §5.1); a
            // reset alerts nobody. An L0 reminder that climbed to a supervisor
            // (rule 8) leaves the case at L0, so it is not an escalation.
            CaseQueue::EscalatedToMe => "c.escalation_level > 0 AND EXISTS (SELECT 1 FROM sla.escalation_alerts a
                JOIN sla.escalation_events e ON e.id = a.event_id
                WHERE e.case_id = c.id AND a.staff_id = access.current_staff_id() AND a.at_level > 0
                  AND e.occurred_at >= coalesce((SELECT max(r.occurred_at) FROM sla.escalation_events r
                    WHERE r.case_id = c.id AND r.trigger = 'reset'), '-infinity'))",
            // Four-eyes: never a proposal or an interim reply of my own. A
            // proposal is undecided exactly while the case is pending_approval.
            // A hold request (#364) or a no-response request (#366) waits for a
            // supervisor, never its asker; an office head cannot decide one,
            // so it is not listed for them.
            CaseQueue::Approvals => "EXISTS (SELECT 1 FROM cases.resolution_proposals p
                    WHERE p.case_id = c.id AND p.decision IS NULL AND p.proposed_by <> access.current_staff_id())
                OR EXISTS (SELECT 1 FROM sla.interim_replies r JOIN sla.case_clocks k ON k.id = r.clock_id
                    WHERE r.case_id = c.id AND k.stopped_at IS NULL AND r.sent_by <> access.current_staff_id()
                      AND NOT EXISTS (SELECT 1 FROM sla.extensions x WHERE x.interim_reply_id = r.id))
                OR (sla.staff_acts_as(ARRAY['supervisor']) IS NOT NULL AND EXISTS (SELECT 1 FROM cases.hold_requests q
                    WHERE q.case_id = c.id AND q.decision IS NULL AND q.requested_by <> access.current_staff_id()))
                OR (sla.staff_acts_as(ARRAY['supervisor']) IS NOT NULL AND EXISTS (SELECT 1 FROM cases.no_response_requests n
                    WHERE n.case_id = c.id AND n.decision IS NULL AND n.requested_by <> access.current_staff_id()))",
            // Appeals I claimed, and unclaimed ones outside my offices (#174).
            CaseQueue::Appeals => "c.state = 'appeal' AND EXISTS (SELECT 1 FROM cases.appeals ap WHERE ap.case_id = c.id
                AND (ap.appellate_officer_id = access.current_staff_id()
                  OR (ap.appellate_officer_id IS NULL AND NOT EXISTS (SELECT 1 FROM access.staff_scopes s
                    WHERE s.staff_user_id = access.current_staff_id() AND s.office_id = c.lead_office_id))))",
            CaseQueue::IndependentQueue => "c.state <> 'closed' AND c.sensitivity = 'senior_official'",
            // A spam suggestion nobody rejected on a case still in triage
            // (Q140). The AI only suggests: a triage officer rejects it, or
            // accepts it and closes the case as not accepted (T4).
            CaseQueue::SuspectedSpam => "c.state IN ('registered', 'triage') AND EXISTS (SELECT 1 FROM ai.suggestions s
                WHERE s.case_id = c.id AND s.capability = 'spam' AND (s.decision IS NULL OR s.decision = 'accepted'))",
        };
    }
}
