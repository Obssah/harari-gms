<?php

namespace App\Domain\Cases;

/**
 * The queue tabs of the staff console (screen C03; staff-console-map.md
 * §4). A queue is a filter over cases, never a state, and it runs inside
 * RLS and the exclusion set. "Translation requests" comes later.
 *
 * "Suspected spam" (C03; feature-screen-map.md, "Spam into a reviewable
 * queue"; Q140) lists the new cases the AI flagged as spam, for a triage
 * officer to confirm or reject. Nothing is closed or hidden for them.
 */
enum CaseQueue: string
{
    case Triage = 'triage';
    case MyCases = 'my_cases';
    case NotAccepted = 'not_accepted';
    case AwaitingCitizen = 'awaiting_citizen';
    case OnHoldReviewDue = 'on_hold_review_due';
    case AtRiskOrBreached = 'at_risk_or_breached';
    case EscalatedToMe = 'escalated_to_me';
    case Approvals = 'approvals';
    case Appeals = 'appeals';
    case IndependentQueue = 'independent_queue';
    case SuspectedSpam = 'suspected_spam';

    /**
     * The roles that see this tab ("Who sees it", §4).
     *
     * @return non-empty-list<string>
     */
    public function roles(): array
    {
        return match ($this) {
            self::Triage, self::SuspectedSpam => ['triage_officer'],
            self::MyCases => ['case_officer', 'independent_queue_handler'],
            self::NotAccepted, self::AwaitingCitizen, self::OnHoldReviewDue => ['case_officer', 'supervisor'],
            self::AtRiskOrBreached => ['case_officer', 'supervisor', 'office_head'],
            self::EscalatedToMe => ['supervisor', 'office_head', 'grievance_office_head'],
            self::Approvals => ['supervisor', 'office_head'],
            self::Appeals => ['appellate_officer'],
            self::IndependentQueue => ['independent_queue_handler'],
        };
    }
}
