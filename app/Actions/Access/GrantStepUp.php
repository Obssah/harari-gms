<?php

namespace App\Actions\Access;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Models\StaffUser;
use App\Support\Auth\TotpVerifier;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * The step-up dialog (C01b; ADR-0023): a fresh TOTP code grants one action,
 * on one case or none, for 5 minutes, once.
 *
 * Both outcomes are audited with the staff IP address (data-model.md §8).
 * A wrong code counts towards the account lock like a failed sign-in, so a
 * stolen session cannot guess its way through.
 */
final class GrantStepUp
{
    public function __construct(
        private readonly TotpVerifier $totp,
        private readonly AuditWriter $audit,
    ) {}

    public function handle(StaffUser $user, string $action, ?string $caseId, #[SensitiveParameter] string $code, ?string $ip): bool
    {
        if (! $this->totp->verify($user, $code)) {
            StaffContext::run($user->id, function () use ($user, $action, $caseId, $ip): void {
                $lockedNow = (bool) DB::scalar('SELECT access.sign_in_failed(?)', [$user->id]);

                $this->audit->record(AuditEvent::staff($user->id, 'auth.step_up_failed', caseId: $caseId, data: ['for' => $action], sourceIp: $ip));

                if ($lockedNow) {
                    $this->audit->record(AuditEvent::staff($user->id, 'auth.account_locked', data: [
                        'failures' => (int) DB::scalar('SELECT access.sign_in_failure_limit()'),
                    ], sourceIp: $ip));
                }
            });

            return false;
        }

        StaffContext::run($user->id, function () use ($user, $action, $caseId, $ip): void {
            $grantId = (string) DB::scalar('SELECT access.record_step_up(?, ?::uuid)', [$action, $caseId]);

            $this->audit->record(AuditEvent::staff(
                $user->id,
                'auth.step_up',
                caseId: $caseId,
                subject: 'access.step_up_grants:'.$grantId,
                data: ['for' => $action],
                sourceIp: $ip,
            ));
        });

        return true;
    }
}
