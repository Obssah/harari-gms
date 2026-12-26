<?php

namespace App\Filament\Support;

/**
 * A page whose step-up dialogs act on one case (C01b): the dialog names
 * that case above the code field, as the prototype's "Case: GMS-…".
 */
interface NamesStepUpCase
{
    /** The case number the page's step-up actions act on, or null when there is none. */
    public function stepUpCaseReference(): ?string;
}
