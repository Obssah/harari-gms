<?php

namespace App\Actions\Access;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * A completed sign-in: resets the failure count, inside the person's own
 * RLS context, and audits it with the staff IP address (ADR-0023).
 *
 * It returns the failures counted since the person last signed in, so the
 * sign-in page can tell them (ASVS V6.3.5; issue #817; Q232).
 */
final class RecordSignIn
{
    public function __construct(private readonly AuditWriter $audit) {}

    /**
     * "demo" is a demo account's one-click sign-in on staging, with no address (ADR-0048).
     *
     * @param  'password'|'totp'|'recovery_code'|'demo'  $factor
     */
    public function handle(StaffUser $user, string $factor, ?string $ip): int
    {
        $failures = $user->failed_sign_ins;

        StaffContext::run($user->id, function () use ($user, $factor, $ip): void {
            DB::select('SELECT access.sign_in_succeeded()');

            $this->audit->record(AuditEvent::staff($user->id, 'auth.signed_in', data: ['factor' => $factor], sourceIp: $ip));
        });

        return $failures;
    }
}
