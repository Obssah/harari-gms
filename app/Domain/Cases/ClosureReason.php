<?php

namespace App\Domain\Cases;

/**
 * How a closed case was closed (domain-model.md §1.4).
 */
enum ClosureReason: string
{
    case Resolved = 'resolved';
    case AppealDismissed = 'appeal_dismissed';
    case Redirected = 'redirected';
    case NotAccepted = 'not_accepted';
    case Withdrawn = 'withdrawn';
    case NoResponse = 'no_response';
    case Merged = 'merged';

    /** T16: only these closures can still be appealed, within the appeal window. */
    public function isAppealable(): bool
    {
        return $this === self::Redirected || $this === self::NotAccepted;
    }
}
