<?php

namespace App\Filament\Auth;

use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Validation\ValidationException;

/**
 * Filament's authenticator-app provider, with full re-authentication before
 * new recovery codes are made (ASVS V7.5.1; issue #759; Q212).
 *
 * Filament asks for the current password and a code from the app before
 * the app is turned off. For new recovery codes it marks the code
 * "required without password", so the password alone was enough. Here the
 * code is needed as well; Filament's own rule still checks that it is a
 * current one, used once. Bound in place of AppAuthentication
 * (StaffSiteServiceProvider), which both panels make.
 */
final class StaffAppAuthentication extends AppAuthentication
{
    public const REGENERATE = 'regenerateAppAuthenticationRecoveryCodes';

    /**
     * @return array<Action>
     */
    public function getActions(): array
    {
        return array_map(
            static fn (Action $action): Action => $action->getName() === self::REGENERATE
                ? $action->before(self::requireCode(...))
                : $action,
            parent::getActions(),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, mixed>  $mountedActions
     */
    private static function requireCode(array $data, array $mountedActions): void
    {
        $code = $data['code'] ?? null;

        if (! is_string($code) || trim($code) === '') {
            $index = count($mountedActions) - 1;

            throw ValidationException::withMessages([
                "mountedActions.{$index}.data.code" => __('Enter a code from your authenticator app.'),
            ]);
        }
    }
}
