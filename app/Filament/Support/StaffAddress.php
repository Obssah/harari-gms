<?php

namespace App\Filament\Support;

/**
 * The staff member's address for the audit of a step-up or a
 * configuration change (data-model.md §8: staff actions are audited with
 * the staff IP). Staff only: the staff panels run only on the staff site
 * (ADR-0020), and nothing here is stored outside the audit chain. One of
 * the few files ProjectRulesTest lets read a client address.
 */
final class StaffAddress
{
    public static function current(): ?string
    {
        return request()->ip();
    }
}
