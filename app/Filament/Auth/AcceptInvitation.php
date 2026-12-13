<?php

namespace App\Filament\Auth;

use App\Actions\Access\RedeemStaffInvitation;
use App\Domain\Access\InvitationNotUsable;
use App\Filament\Support\StaffAddress;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * The page a new staff member opens from their invitation e-mail
 * (ADR-0033; Q226; issue #797): /invitation/{token} on the staff site,
 * before any sign-in. They choose their own password twice; it must meet
 * the staff rule. An expired, used or unknown link gets one answer for
 * all. Then they sign in and set up an authenticator app (ADR-0023).
 *
 * The token is in the page's address, as the e-mail gave it, and in the
 * page's locked state, which the browser cannot change; it is never shown
 * as text, logged or kept, and the site sends no Referer
 * (SecurityHeaders). Five tries a minute per address.
 */
final class AcceptInvitation extends SimplePage
{
    use WithRateLimiting;

    /**
     * The link's token: 43 URL-safe characters. Anything else is 404 from
     * the page itself, so the answer still has the panel's middleware
     * (no-store among them).
     */
    public const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

    #[Locked]
    public string $token = '';

    /** Typed by the joiner; cleared after every try that fails. */
    public string $password = '';

    public string $passwordConfirmation = '';

    public function mount(string $token): void
    {
        abort_unless(preg_match(self::TOKEN_PATTERN, $token) === 1, 404);
        $this->token = $token;
    }

    public function getTitle(): string
    {
        return __('Choose your password');
    }

    public function getHeading(): string
    {
        return __('Choose your password');
    }

    public function getSubheading(): string
    {
        return __('Your new Harari GMS staff account. This link works once, within 24 hours of the e-mail.');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('password')
                    ->label(__('Password (8 to 128 characters)'))
                    ->password()
                    ->revealable()
                    ->autocomplete('new-password')
                    ->required()
                    ->maxLength(128),
                TextInput::make('passwordConfirmation')
                    ->label(__('The same password again'))
                    ->password()
                    ->autocomplete('new-password')
                    ->required()
                    ->maxLength(128),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('accept')
                    ->footer([
                        Actions::make([
                            Action::make('accept')
                                ->label(__('Set my password'))
                                ->submit('accept'),
                        ])->fullWidth()->key('form-actions'),
                    ]),
            ]);
    }

    public function accept(RedeemStaffInvitation $redeem): void
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $e) {
            Notification::make()
                ->danger()
                ->title(__('Too many tries. Wait :seconds seconds.', ['seconds' => $e->secondsUntilAvailable]))
                ->send();

            return;
        }

        $this->passwordForm()->validate();
        [$password, $confirmation] = [$this->password, $this->passwordConfirmation];
        $this->password = '';
        $this->passwordConfirmation = '';

        try {
            $redeem->handle($this->token, $password, $confirmation, StaffAddress::current());
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['password' => $e->validator->errors()->get('password')]);
        } catch (InvitationNotUsable) {
            Notification::make()
                ->danger()
                ->title(__('This invitation link cannot be used.'))
                ->body(__('It may have expired, or been used already. Ask your administrator for a new one.'))
                ->persistent()
                ->send();

            return;
        }

        Notification::make()
            ->success()
            ->title(__('Your password is set.'))
            ->body(__('Sign in now. You will then set up an authenticator app.'))
            ->persistent()
            ->send();

        $this->redirect(Filament::getLoginUrl());
    }

    private function passwordForm(): Schema
    {
        return $this->getSchema('form') ?? throw new \LogicException('The invitation page has no form.');
    }
}
