<?php

namespace App\Domain\Cases;

/**
 * The queue tabs of the staff console (screen C03; staff-console-map.md
 * §4). A queue is a filter over cases, never a state, and it runs inside
 * RLS and the exclusion set. "At risk / breached", "Escalated to me" and
 * "Translation requests" come later.
 */
enum CaseQueue: string
{
    case Triage = 'triage';
    case MyCases = 'my_cases';
    case NotAccepted = 'not_accepted';
    case AwaitingCitizen = 'awaiting_citizen';
    case OnHoldReviewDue = 'on_hold_review_due';
    case Approvals = 'approvals';
    case Appeals = 'appeals';
    case IndependentQueue = 'independent_queue';

    /**
     * The roles that see this tab ("Who sees it", §4).
     *
     * @return non-empty-list<string>
     */
    public function roles(): array
    {
        return match ($this) {
            self::Triage => ['triage_officer'],
            self::MyCases => ['case_officer', 'independent_queue_handler'],
            self::NotAccepted, self::AwaitingCitizen, self::OnHoldReviewDue => ['case_officer', 'supervisor'],
            self::Approvals => ['supervisor', 'office_head'],
            self::Appeals => ['appellate_officer'],
            self::IndependentQueue => ['independent_queue_handler'],
        };
    }
}
