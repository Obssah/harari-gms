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
 */
final class RecordSignIn
{
    public function __construct(private readonly AuditWriter $audit) {}

    /**
     * @param  'password'|'totp'|'recovery_code'  $factor
     */
    public function handle(StaffUser $user, string $factor, ?string $ip): void
    {
        StaffContext::run($user->id, function () use ($user, $factor, $ip): void {
            DB::select('SELECT access.sign_in_succeeded()');

            $this->audit->record(AuditEvent::staff($user->id, 'auth.signed_in', data: ['factor' => $factor], sourceIp: $ip));
        });
    }
}
