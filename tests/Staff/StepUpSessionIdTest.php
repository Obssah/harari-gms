<?php

use App\Filament\Support\StepUpCode;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Auth\StaffSessionRegistry;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/*
| A step-up is a re-authentication, so a right code gives the session a
| new id and destroys the old one, as a sign-in does (ASVS V7.2.4; issue
| #821). The session keeps what it holds and its place in the person's
| list of sessions. The site runs as gms_staff. Synthetic people only.
*/

function suiStaff(string $email, string $secret): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = 'synthetic-password-8';
    $user->app_authentication_secret_enc = $secret;
    $user->mfa_confirmed_at = now();
    $user->save();

    return $user->refresh();
}

/** Grants a step-up the way an action's form does. */
function suiGrant(string $code): void
{
    StepUpCode::grant(Action::make('synthetic'), 'access.reset_invitation_resend', null, [StepUpCode::FIELD => $code]);
}

beforeEach(function () {
    Cache::flush();
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    $this->secret = (new Google2FA)->generateSecretKey();
    $this->user = suiStaff('sui1@gms.invalid', $this->secret);
    DB::statement('SET ROLE gms_staff');

    $this->actingAs($this->user);
    session()->start();
    StaffSession::start(session()->driver());
    session()->put('synthetic_draft', 'kept');
    session()->save();
    $this->registry = app(StaffSessionRegistry::class);
    $this->registry->add($this->user->id, session()->getId());
});

it('gives the session a new id at a right code, and destroys the old one', function () {
    $before = session()->getId();
    $startedAt = $this->registry->list($this->user->id, $before, session()->driver()->getHandler())[0]['started_at'];
    $this->travel(5)->seconds();

    suiGrant((new Google2FA)->getCurrentOtp($this->secret));

    $after = session()->getId();
    $list = $this->registry->list($this->user->id, $after, session()->driver()->getHandler());

    expect($after)->not->toBe($before)
        ->and(session()->driver()->getHandler()->read($before))->toBe('')
        ->and(session()->get('synthetic_draft'))->toBe('kept')
        ->and(StaffSession::endReason(session()->driver(), $this->user))->toBeNull()
        ->and($list)->toHaveCount(1)
        ->and($list[0]['current'])->toBeTrue()
        ->and($list[0]['started_at'])->toBe($startedAt);
});

it('keeps the session id when the code is wrong', function () {
    $before = session()->getId();

    expect(fn () => suiGrant('000000'))->toThrow(Halt::class)
        ->and(session()->getId())->toBe($before)
        ->and($this->registry->list($this->user->id, $before, session()->driver()->getHandler()))->toHaveCount(1);
});
