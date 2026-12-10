<?php

namespace App\Domain\Audit;

/**
 * What a legal hold covers (data-model.md §9; Q47).
 */
enum LegalHoldScope: string
{
    case Case = 'case';
    case Office = 'office';
    case All = 'all';
}
