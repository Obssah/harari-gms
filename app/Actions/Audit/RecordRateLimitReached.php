<?php

namespace App\Actions\Audit;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Events\RateLimitReached;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes abuse.rate_limited to the audit chain when a rate limit refuses
 * a request (ASVS V16.3.3; Q233). A flood is what trips a limit, so only
 * the first refusal of each limiter in a window is written (for staff, of
 * each limiter and person): a flood cannot fill the chain, or queue every
 * request behind the chain's one lock.
 *
 * A citizen event names the limiter and the route only. A staff event is
 * the staff member's, with their IP, written in a transaction of its own
 * so it is kept although the request is refused.
 */
final class RecordRateLimitReached
{
    /** One event per limiter (and staff member) per window, in seconds. */
    public const WINDOW = 60;

    public function __construct(private readonly AuditWriter $audit) {}

    public function handle(RateLimitReached $event): void
    {
        $key = 'gms:rate-limit-audited:'.hash('sha256', $event->limiter.'|'.($event->staffId ?? ''));
        if (! Cache::add($key, true, self::WINDOW)) {
            return;
        }

        $data = ['limiter' => $event->limiter, 'route' => $event->route];

        if ($event->staffId === null) {
            DB::transaction(fn () => $this->audit->record(AuditEvent::citizen('abuse.rate_limited', data: $data)));

            return;
        }

        $staffId = $event->staffId;
        StaffContext::run($staffId, fn () => $this->audit->record(
            AuditEvent::staff($staffId, 'abuse.rate_limited', data: $data, sourceIp: $event->sourceIp),
        ));
    }
}
