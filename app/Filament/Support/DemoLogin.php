<?php

namespace App\Filament\Support;

use App\Actions\Access\DemoSignIn;
use App\Models\StaffUser;
use Filament\Facades\Filament;

/**
 * A "Demo sign-in" button's click (ADR-0048): signs in as the demo account
 * $key on the staff panel, with a new session id, then records the
 * sign-in as Login::authenticate does (DemoSignIn).
 */
final class DemoLogin
{
    /** The demo account now signed in; null when demo sign-in is off or there is no such active demo account. */
    public static function signIn(string $key): ?StaffUser
    {
        $demo = app(DemoSignIn::class);
        $user = $demo->account($key);
        $panel = Filament::getPanel('staff');

        if ($user === null || $panel === null || ! $user->canAccessPanel($panel)) {
            return null;
        }

        Filament::auth()->login($user);
        $session = session()->driver();
        $session->regenerate();
        $demo->started($user, $session);

        return $user;
    }
}
