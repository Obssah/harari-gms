<?php

namespace App\Domain\Cases;

/**
 * The appellate officer's decision on an appeal (domain-model.md T17,
 * T18). The database holds the same list in cases.appeals.decision
 * (issue #176).
 */
enum AppealDecision: string
{
    /** T17: the case goes back to a lead office with a new resolution clock. */
    case Upheld = 'upheld';

    /** T18: the case closes as appeal_dismissed. */
    case Dismissed = 'dismissed';

    public function action(): CaseAction
    {
        return match ($this) {
            self::Upheld => CaseAction::UpholdAppeal,
            self::Dismissed => CaseAction::DismissAppeal,
        };
    }
}
