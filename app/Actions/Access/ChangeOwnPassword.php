<?php

namespace App\Actions\Access;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;

/**
 * A staff member changes their own password from the profile page
 * (ADR-0023). Runs in their own RLS context: gms_staff may change only its
 * own credentials (data-model.md §5.2). The caller has checked the current
 * password and the password rules, and hands over the new hash.
 */
final class ChangeOwnPassword
{
    public function __construct(private readonly AuditWriter $audit) {}

    public function handle(StaffUser $user, string $passwordHash): void
    {
        StaffContext::run($user->id, function () use ($user, $passwordHash): void {
            $user->password_hash = $passwordHash;
            $user->save();

            $this->audit->record(AuditEvent::staff($user->id, 'auth.password_changed'));
        });
    }
}
