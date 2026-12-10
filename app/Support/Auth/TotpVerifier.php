<?php

namespace App\Support\Auth;

use App\Models\StaffUser;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use LogicException;
use SensitiveParameter;

/**
 * Checks a staff member's TOTP code with the staff panel's own
 * authenticator-app provider, with replay protection on. Sign-in and
 * step-up share its record of the last accepted time step, so a code used
 * to sign in cannot be used again for a step-up (ADR-0023: a fresh code).
 */
final class TotpVerifier
{
    public function verify(StaffUser $user, #[SensitiveParameter] string $code): bool
    {
        $secret = $user->getAppAuthenticationSecret();

        if ($secret === null || preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        $provider = Filament::getPanel('staff')?->getMultiFactorAuthenticationProviders()['app'] ?? null;

        if (! $provider instanceof AppAuthentication) {
            throw new LogicException('No staff panel with an authenticator-app provider: step-up runs on the staff site only.');
        }

        return $provider->verifyCode($code, $secret, shouldPreventCodeReuse: true);
    }
}
