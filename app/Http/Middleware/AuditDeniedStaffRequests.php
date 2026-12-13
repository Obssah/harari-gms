<?php

namespace App\Http\Middleware;

use App\Audit\AuditEvent;
use App\Audit\AuditWriter;
use App\Filament\Support\StaffAddress;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A signed-in staff member who is refused a page or a Livewire update
 * (403), or asks for something they may not see (404, as for a case
 * outside their scope), leaves an auth.access_denied event in the audit
 * chain, with the route and the staff IP (ASVS V16.3.2; Q210; issue #755).
 *
 * Listed first among the auth middleware of both panels, it runs after
 * AuthenticateStaff all the same, because Laravel moves authentication
 * middleware to the front. So the 403 that AuthenticateStaff gives someone
 * without a role for the panel never reaches it: AuthenticateStaff calls
 * record() itself for that refusal. The event is written in a transaction
 * of its own, outside SetStaffContext, so it is kept even when the
 * request's own transaction is not. Someone whose session the site has
 * just ended is no longer signed in, and leaves no event here (that end is
 * audited by itself).
 */
final class AuditDeniedStaffRequests
{
    /** @var list<int> */
    public const STATUSES = [Response::HTTP_FORBIDDEN, Response::HTTP_NOT_FOUND];

    public function __construct(private readonly AuditWriter $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $user = Filament::auth()->user();
        if ($user instanceof StaffUser && in_array($response->getStatusCode(), self::STATUSES, true)) {
            $this->record($user, $request, $response->getStatusCode());
        }

        return $response;
    }

    public function record(StaffUser $user, Request $request, int $status): void
    {
        $data = [
            'status' => $status,
            'route' => $request->route()?->getName(),
            'method' => $request->method(),
        ];

        StaffContext::run($user->id, function () use ($user, $data): void {
            $this->audit->record(AuditEvent::staff($user->id, 'auth.access_denied', data: $data, sourceIp: StaffAddress::current()));
        });
    }
}
