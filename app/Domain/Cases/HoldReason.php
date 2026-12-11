<?php

namespace App\Domain\Cases;

/**
 * Why a case is on hold (domain-model.md S6): a court case on the same
 * matter, or another authority's statutory process. The database holds
 * the same list in cases.holds (issue #154).
 */
enum HoldReason: string
{
    case CourtCase = 'court_case';
    case StatutoryProcess = 'statutory_process';
}
