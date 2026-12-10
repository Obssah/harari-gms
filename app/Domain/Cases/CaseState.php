<?php

namespace App\Domain\Cases;

/**
 * The internal states of a case (domain-model.md §1.2). The database holds
 * the same list (cases_state_known) and changes the state only through
 * cases.apply_transition.
 */
enum CaseState: string
{
    case Registered = 'registered';
    case Triage = 'triage';
    case Assigned = 'assigned';
    case Investigation = 'investigation';
    case AwaitingCitizen = 'awaiting_citizen';
    case OnHold = 'on_hold';
    case PendingApproval = 'pending_approval';
    case Resolved = 'resolved';
    case Appeal = 'appeal';
    case Closed = 'closed';

    public function isOpen(): bool
    {
        return $this !== self::Closed;
    }
}
