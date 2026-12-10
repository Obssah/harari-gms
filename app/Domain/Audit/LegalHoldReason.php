<?php

namespace App\Domain\Audit;

/**
 * Why a legal hold is placed (Q47). The free-text reason says more.
 */
enum LegalHoldReason: string
{
    case Litigation = 'litigation';
    case Investigation = 'investigation';
    case Regulator = 'regulator';
    case Audit = 'audit';
    case Other = 'other';
}
