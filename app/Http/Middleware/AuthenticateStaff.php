<?php

namespace App\Http\Middleware;

use App\Actions\Access\EndStaffSession;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Auth\StaffSessionRegistry;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;

/**
 * Filament's Authenticate, with the staff session limits of ADR-0023
 * (App\Support\Auth\StaffSession): 15 minutes idle, 10 hours in all, and
 * an end when the account's roles change or it is locked or disabled.
 *
 * It lives here, not in a middleware of its own, because Laravel moves
 * authentication middleware to the front of the stack: a separate check
 * would run after Filament had already answered a locked account with a
 * 403. Here, such a session is ended, audited and signed out, and the
 * person is sent to the sign-in page.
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

            if ($reason !== null) {
                app(EndStaffSession::class)->handle($user, $reason);
                app(StaffSessionRegistry::class)->remove($user->id, $request->session()->getId());

                Filament::auth()->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        parent::authenticate($request, $guards);

        StaffSession::touch($request->session());

        $user = Filament::auth()->user();
        if ($user instanceof StaffUser) {
            app(StaffSessionRegistry::class)->touch($user->id, $request->session()->getId());
        }
    }
}
