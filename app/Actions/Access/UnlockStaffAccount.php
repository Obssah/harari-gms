<?php

namespace App\Actions\Access;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * An administrator unlocks another person's account (ADR-0023). The
 * database checks the caller (access.unlock_staff): a valid administrator
 * assignment, never the person themselves. The admin screen (D11) calls this.
 */
final class UnlockStaffAccount
{
    public function __construct(private readonly AuditWriter $audit) {}

    public function handle(StaffUser $administrator, StaffUser $locked): void
    {
        StaffContext::run($administrator->id, function () use ($administrator, $locked): void {
            DB::select('SELECT access.unlock_staff(?)', [$locked->id]);

            $this->audit->record(AuditEvent::staff(
                $administrator->id,
                'access.account_unlocked',
                role: 'administrator',
                subject: 'access.staff_users:'.$locked->id,
            ));
        });
    }
}
