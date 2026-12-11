<?php

namespace App\Domain\Sla;

/**
 * Why the case needs more time, sent to the citizen in an interim reply
 * before any extension (sla-escalation.md §3). The database holds the
 * same list in sla.interim_replies (issue #125).
 */
enum InterimReason: string
{
    case WaitingOtherOffice = 'waiting_other_office';
    case FieldVisitNeeded = 'field_visit_needed';
    case ComplexMatter = 'complex_matter';
    case LegalAdviceNeeded = 'legal_advice_needed';
    case HighVolume = 'high_volume';
}
