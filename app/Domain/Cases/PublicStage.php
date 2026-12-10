<?php

namespace App\Domain\Cases;

/**
 * What the citizen sees (domain-model.md §1.5). Computed from the state
 * only: staff never type it, and nothing from internal notes reaches it.
 * A merged case shows its primary case's stage; the caller looks that up.
 */
enum PublicStage: string
{
    case Received = 'received';
    case InitialReview = 'initial_review';
    case BeingLookedInto = 'being_looked_into';
    case DecisionMade = 'decision_made';
    case Appeal = 'appeal';
    case Closed = 'closed';

    public static function of(CaseState $state): self
    {
        return match ($state) {
            CaseState::Registered => self::Received,
            CaseState::Triage => self::InitialReview,
            CaseState::Assigned,
            CaseState::Investigation,
            CaseState::AwaitingCitizen,
            CaseState::OnHold,
            CaseState::PendingApproval => self::BeingLookedInto,
            CaseState::Resolved => self::DecisionMade,
            CaseState::Appeal => self::Appeal,
            CaseState::Closed => self::Closed,
        };
    }
}
