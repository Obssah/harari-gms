<?php

namespace App\Actions\Access;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Domain\Access\RoleChangeNotFound;
use App\Domain\Access\RoleChangeRefused;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * An administrator unlocks another person's account (ADR-0023). The
 * database checks the caller (access.unlock_staff): a valid administrator
 * assignment, never the person themselves. The D11 accounts page calls
 * this (issue #422), so a refusal comes back as a message it can show.
 */
final class UnlockStaffAccount
{
    public function __construct(private readonly AuditWriter $audit) {}

    /** @throws RoleChangeRefused|RoleChangeNotFound */
    public function handle(StaffUser $administrator, string $lockedId): void
    {
        try {
            StaffContext::run($administrator->id, function () use ($administrator, $lockedId): void {
                DB::select('SELECT access.unlock_staff(?::uuid)', [$lockedId]);

                $this->audit->record(AuditEvent::staff(
                    $administrator->id,
                    'access.account_unlocked',
                    role: 'administrator',
                    subject: 'access.staff_users:'.$lockedId,
                ));
            });
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                '42501' => new RoleChangeRefused('Only another administrator can unlock a staff account.', previous: $e),
                'P0002', '22P02' => new RoleChangeNotFound('That account is not locked.', previous: $e),
                default => $e,
            };
        }
    }
}
