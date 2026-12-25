<?php

namespace App\Filament\Support;

use App\Actions\Access\GrantStepUp;
use App\Models\StaffUser;
use App\Support\Auth\DemoMode;
use App\Support\Auth\StaffSessionRegistry;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use LogicException;

/**
 * The step-up dialog (C01b; ADR-0023) as a field on an action's form: a
 * fresh authenticator code, granted for one action and spent by it.
 *
 * A wrong code is audited and counts towards the account lock
 * (GrantStepUp); the action stops with the dialog still open.
 *
 * A right code is a re-authentication, so the session gets a new id and
 * the old one is destroyed (ASVS V7.2.4; issue #821), as at sign-in. The
 * session keeps what it holds, its idle and absolute clocks included, and
 * its place in the person's list of sessions.
 *
 * In a demo session (ADR-0048) the field shows the demo account's current
 * code: strangers share the account and its authenticator, and the check
 * itself stays the same.
 */
final class StepUpCode
{
    public const FIELD = 'step_up_code';

    public static function field(): TextInput
    {
        return TextInput::make(self::FIELD)
            ->label(__('Authenticator code'))
            ->helperText(fn (): string => DemoMode::session()
                ? __('Demo sign-in: the current code is :code. If it is refused, wait for the next one (a new code comes every 30 seconds).', ['code' => self::demoCode()])
                : __('A fresh code from your authenticator app. It allows this one change.'))
            ->required()
            ->regex('/^[0-9]{6}$/')
            ->autocomplete('one-time-code')
            ->extraInputAttributes(['inputmode' => 'numeric']);
    }

    /**
     * Grants $stepUp for the signed-in person, or halts $action.
     *
     * @param  array<string, mixed>  $data  the action's form data
     */
    public static function grant(Action $action, string $stepUp, ?string $caseId, array $data): void
    {
        $code = $data[self::FIELD] ?? null;

        if (! is_string($code) || ! app(GrantStepUp::class)->handle(self::user(), $stepUp, $caseId, $code, StaffAddress::current())) {
            Notification::make()->danger()->title(__('That code is not right. Try the newest code.'))->send();
            $action->halt();
        }

        $session = session()->driver();
        $old = $session->getId();
        $session->migrate(true);
        app(StaffSessionRegistry::class)->replace(self::user()->id, $old, $session->getId());
    }

    /** The demo account's current authenticator code, shown in its own step-up dialog only. */
    private static function demoCode(): string
    {
        $provider = Filament::getPanel('staff')?->getMultiFactorAuthenticationProviders()['app'] ?? null;
        $user = self::user();

        return $provider instanceof AppAuthentication && DemoMode::isDemo($user) ? $provider->getCurrentCode($user) : '';
    }

    public static function user(): StaffUser
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser) {
            throw new LogicException('A step-up is for a signed-in staff member.');
        }

        return $user;
    }
}
