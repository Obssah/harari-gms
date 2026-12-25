<?php

namespace App\Http\Middleware;

use App\Actions\Access\EndStaffSession;
use App\Models\StaffUser;
use App\Support\Auth\DemoMode;
use App\Support\Auth\StaffSession;
use App\Support\Auth\StaffSessionRegistry;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Filament's Authenticate, with the staff session limits of ADR-0023
 * (App\Support\Auth\StaffSession): 15 minutes idle, 10 hours in all, and
 * an end when the account's roles change or it is locked or disabled. A
 * demo session (ADR-0048) also ends once demo sign-in is switched off.
 *
 * It lives here, not in a middleware of its own, because Laravel moves
 * authentication middleware to the front of the stack: a separate check
 * would run after Filament had already answered a locked account with a
 * 403. Here, such a session is ended, audited and signed out, and the
 * person is sent to the sign-in page.
 *
 * A signed-in person refused the panel itself (a 403 for no role in it)
 * leaves an auth.access_denied event, as AuditDeniedStaffRequests records
 * for refusals further in (issue #755).
 */
final class AuthenticateStaff extends Authenticate
{
    /**
     * @param  array<string>  $guards
     */
    protected function authenticate($request, array $guards): void
    {
        $user = Filament::auth()->user();

        if ($user instanceof StaffUser) {
            $reason = StaffSession::endReason($request->session(), $user);
            if ($reason === null && DemoMode::isDemo($user) && ! DemoMode::enabled()) {
                $reason = 'demo_off';
            }

            if ($reason !== null) {
                app(EndStaffSession::class)->handle($user, $reason);
                app(StaffSessionRegistry::class)->remove($user->id, $request->session()->getId());

                Filament::auth()->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        try {
            parent::authenticate($request, $guards);
        } catch (HttpExceptionInterface $e) {
            $user = Filament::auth()->user();
            if ($user instanceof StaffUser && in_array($e->getStatusCode(), AuditDeniedStaffRequests::STATUSES, true)) {
                app(AuditDeniedStaffRequests::class)->record($user, $request, $e->getStatusCode());
            }

            throw $e;
        }

        StaffSession::touch($request->session());

        $user = Filament::auth()->user();
        if ($user instanceof StaffUser) {
            app(StaffSessionRegistry::class)->touch($user->id, $request->session()->getId());
        }
    }
}
