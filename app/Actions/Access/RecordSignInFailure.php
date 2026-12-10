<?php

namespace App\Actions\Access;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/**
 * Counts a failed sign-in against a known staff account, locks the account
 * at the limit, and audits both with the staff IP address (ADR-0023).
 *
 * Unknown accounts store nothing: the timebox and the per-IP limit already
 * cover them, and nobody's typed address ends up in the log.
 */
final class RecordSignInFailure
{
    public function __construct(private readonly AuditWriter $audit) {}

    /**
     * @param  'password'|'totp'|'recovery_code'|'locked'|'disabled'  $factor
     */
    public function handle(StaffUser $user, string $factor, ?string $ip): void
    {
        DB::transaction(function () use ($user, $factor, $ip): void {
            $lockedNow = (bool) DB::scalar('SELECT access.sign_in_failed(?)', [$user->id]);

            $this->audit->record(AuditEvent::staff($user->id, 'auth.sign_in_failed', data: ['factor' => $factor], sourceIp: $ip));

            if ($lockedNow) {
                $this->audit->record(AuditEvent::staff($user->id, 'auth.account_locked', data: [
                    'failures' => (int) DB::scalar('SELECT access.sign_in_failure_limit()'),
                ], sourceIp: $ip));
            }
        });
    }
}
