<?php

namespace App\Filament\Auth;

use App\Actions\Access\DemoSignIn;
use App\Actions\Access\RecordSignIn;
use App\Actions\Access\RecordSignInFailure;
use App\Filament\Support\DemoLogin;
use App\Models\StaffUser;
use App\Support\Auth\DemoMode;
use App\Support\Auth\StaffSession;
use App\Support\Auth\StaffSessionRegistry;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Filament's sign-in, without "remember me": a staff session ends after the
 * idle and absolute limits of ADR-0023, never later.
 *
 * It adds the lockout and the sign-in audit trail (ADR-0023):
 * - a wrong password for a known account is counted inside Filament's
 *   timebox (fireFailedEvent), so the extra work does not reveal which
 *   addresses exist;
 * - a wrong TOTP or recovery code is counted too; the password was right,
 *   so there is nothing left to hide;
 * - a completed sign-in resets the count and starts the session clock;
 * - the person is told how many tries failed since they last signed in,
 *   so a guess at their password or second factor does not go unnoticed
 *   (ASVS V6.3.5; issue #817; Q232).
 *
 * On staging it can also offer "Demo sign-in" (ADR-0048): a button per
 * demo account, under the form, that signs in as that account without a
 * password or a code (DemoSignIn). Off unless DemoMode::enabled().
 *
 * This file and RestrictStaffNetwork are the only ones that read the
 * client IP (data-model.md §10; ProjectRulesTest).
 */
final class Login extends BaseLogin
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
        ]);
    }

    /**
     * Filament's sign-in content, and the demo buttons under it on staging.
     */
    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE),
                $this->getFormContentComponent(),
                $this->getMultiFactorChallengeFormContentComponent(),
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER),
                $this->demoSignInComponent(),
            ]);
    }

    /**
     * One button per demo account, grouped as on the sign-in page of the
     * Gate D prototype's roles. Shown only on staging with demo sign-in on,
     * and not during a second-factor challenge. Folded until its heading is
     * pressed, on every visit, so the page opens on the normal sign-in form
     * (issue #1252).
     */
    private function demoSignInComponent(): Component
    {
        $roster = DemoMode::roster();
        $groups = [];
        foreach (app(DemoSignIn::class)->available() as $key) {
            $entry = $roster[$key];
            $groups[$entry['group']][] = Action::make('demo_'.str_replace('-', '_', $key))
                ->label($entry['label'])
                ->color('gray')
                ->size('sm')
                ->action(fn () => $this->demoSignIn($key));
        }

        $fieldsets = [];
        foreach ($groups as $group => $actions) {
            $fieldsets[] = Fieldset::make($group)->schema([Actions::make($actions)])->columns(1);
        }

        return Section::make(__('Demo sign-in'))
            ->description(__('Test site with test data only. Choose a role to look around as that staff member: no password and no code. Anyone with this page can use these accounts, and every demo sign-in is recorded.'))
            ->schema($fieldsets)
            ->icon('heroicon-o-user-group')
            ->collapsed()
            ->extraAttributes(['class' => 'console-demo-sign-in'])
            ->visible(fn (): bool => $groups !== [] && blank($this->userUndertakingMultiFactorAuthentication));
    }

    /** Signs in as the demo account $key (DemoLogin), at most 10 times a minute from one browser. */
    private function demoSignIn(string $key): void
    {
        try {
            $this->rateLimit(10);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return;
        }

        if (DemoLogin::signIn($key) === null) {
            Notification::make()->danger()->title(__('That demo sign-in is not available.'))->send();

            return;
        }

        $this->redirect(Filament::getUrl());
    }

    public function authenticate(): ?LoginResponse
    {
        $submittingChallenge = $this->isSubmittingMultiFactorChallenge();
        $secondFactor = data_get($this->data, 'multiFactor.app.useRecoveryCode') ? 'recovery_code' : 'totp';

        try {
            $response = parent::authenticate();
        } catch (ValidationException $e) {
            // A wrong password is reported on data.email and was counted in
            // fireFailedEvent; only the challenge's own errors count here.
            if ($submittingChallenge && $this->isChallengeError($e)) {
                $user = $this->getUserUndertakingMultiFactorAuthentication();

                if ($user instanceof StaffUser) {
                    app(RecordSignInFailure::class)->handle($user, $secondFactor, request()->ip());
                }
            }

            throw $e;
        }

        $user = Filament::auth()->user();

        if ($response !== null && $user instanceof StaffUser) {
            $failures = app(RecordSignIn::class)->handle($user, $submittingChallenge ? $secondFactor : 'password', request()->ip());
            $session = session()->driver();
            StaffSession::start($session);
            app(StaffSessionRegistry::class)->add($user->id, $session->getId());

            if ($failures > 0) {
                Notification::make()
                    ->warning()
                    ->title(trans_choice('One sign-in to your account failed since you last signed in.|:count sign-ins to your account failed since you last signed in.', $failures, ['count' => $failures]))
                    ->body(__('A wrong password or a wrong code was given. If it was not you, change your password and tell an administrator.'))
                    ->persistent()
                    ->send();
            }
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    protected function fireFailedEvent(Guard $guard, ?Authenticatable $user, #[SensitiveParameter] array $credentials): void
    {
        parent::fireFailedEvent($guard, $user, $credentials);

        if ($user instanceof StaffUser) {
            $factor = match (true) {
                $user->status !== 'active' => 'disabled',
                $user->locked_at !== null => 'locked',
                default => 'password',
            };

            app(RecordSignInFailure::class)->handle($user, $factor, request()->ip());
        }
    }

    private function isChallengeError(ValidationException $e): bool
    {
        foreach (array_keys($e->errors()) as $key) {
            if (Str::contains($key, 'multiFactor')) {
                return true;
            }
        }

        return false;
    }
}
