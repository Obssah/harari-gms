<?php

namespace App\Filament\Auth;

use App\Actions\Access\RecordSecondFactorChange;
use App\Models\StaffUser;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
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
 *
 * Each change that went through (set up, turned off, new recovery codes)
 * is audited and ends the person's other sessions (issue #761; Q213).
 */
final class StaffAppAuthentication extends AppAuthentication
{
    public const SET_UP = 'setUpAppAuthentication';

    public const DISABLE = 'disableAppAuthentication';

    public const REGENERATE = 'regenerateAppAuthenticationRecoveryCodes';

    /**
     * @return array<Action>
     */
    public function getActions(): array
    {
        return array_map(
            fn (Action $action): Action => match ($action->getName()) {
                self::SET_UP => $action->after(fn () => $this->recordChange(RecordSecondFactorChange::SET_UP, enabled: true)),
                self::DISABLE => $action->after(fn () => $this->recordChange(RecordSecondFactorChange::TURNED_OFF, enabled: false)),
                self::REGENERATE => $action
                    ->before(self::requireCode(...))
                    ->after(fn () => $this->recordChange(RecordSecondFactorChange::RECOVERY_CODES, enabled: true)),
                default => $action,
            },
            parent::getActions(),
        );
    }

    /**
     * Runs after Filament's own action. Filament's set-up action can return
     * without saving (a set-up started by another user), so the change is
     * recorded only if the app is now on or off as expected.
     *
     * @param  RecordSecondFactorChange::SET_UP|RecordSecondFactorChange::TURNED_OFF|RecordSecondFactorChange::RECOVERY_CODES  $change
     */
    private function recordChange(string $change, bool $enabled): void
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser || $this->isEnabled($user) !== $enabled) {
            return;
        }

        $session = session()->driver();
        app(RecordSecondFactorChange::class)->handle($user, $change, $session->getId(), $session->getHandler());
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
