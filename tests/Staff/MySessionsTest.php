<?php

use App\Filament\Auth\Login;
use App\Filament\Pages\MySessions;
use App\Models\StaffUser;
use App\Support\Auth\StaffSession;
use App\Support\Auth\StaffSessionRegistry;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| "My sessions" (ADR-0023; data-model.md §3.7): see and end one's own
| sessions. The site runs as gms_staff. Synthetic people only.
*/

const SESSIONS_PASSWORD = 'synthetic-password-5';

function sessionsStaff(string $email): StaffUser
{
    $user = new StaffUser(['name' => 'Staff '.$email, 'email' => $email]);
    $user->password_hash = SESSIONS_PASSWORD;
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    return $user->refresh();
}

/** A session on another device: stored in the session handler and the registry. */
function sessionsElsewhere(StaffUser $user, string $sessionId): string
{
    session()->driver()->getHandler()->write($sessionId, serialize(['_token' => 'synthetic']));
    app(StaffSessionRegistry::class)->add($user->id, $sessionId);

    return StaffSessionRegistry::handle($sessionId);
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    $this->user = sessionsStaff('sessions1@gms.invalid');
    DB::statement('SET ROLE gms_staff');
});

it('registers the session at sign-in, by handle only', function () {
    $secret = $this->user->getAppAuthenticationSecret();

    Livewire::test(Login::class)
        ->fillForm(['email' => 'sessions1@gms.invalid', 'password' => SESSIONS_PASSWORD])
        ->call('authenticate')
        ->set('data.multiFactor.app.code', (new Google2FA)->getCurrentOtp((string) $secret))
        ->call('authenticate');

    $list = app(StaffSessionRegistry::class)->list($this->user->id, session()->getId(), session()->driver()->getHandler());

    expect($list)->toHaveCount(1)
        ->and($list[0]['current'])->toBeTrue()
        ->and($list[0]['handle'])->not->toBe(session()->getId())
        ->and(array_keys($list[0]))->toBe(['handle', 'started_at', 'last_seen_at', 'current']);
});

it('lists the person\'s sessions without ever showing a session id', function () {
    StaffSession::start(session()->driver());
    $this->actingAs($this->user);
    app(StaffSessionRegistry::class)->add($this->user->id, session()->getId());
    sessionsElsewhere($this->user, 'synthetic-session-elsewhere-0000000000001');

    $page = Livewire::test(MySessions::class)->assertOk();

    expect($page->instance()->getSessions())->toHaveCount(2)
        ->and($page->html())->not->toContain('synthetic-session-elsewhere')
        ->not->toContain(session()->getId())
        ->toContain('End session')
        ->toContain('This session');
});

it('ends another of the person\'s sessions, and audits it', function () {
    $this->actingAs($this->user);
    app(StaffSessionRegistry::class)->add($this->user->id, session()->getId());
    $handle = sessionsElsewhere($this->user, 'synthetic-session-elsewhere-0000000000002');

    Livewire::test(MySessions::class)->call('endSession', $handle);

    expect(session()->driver()->getHandler()->read('synthetic-session-elsewhere-0000000000002'))->toBe('')
        ->and(app(StaffSessionRegistry::class)->list($this->user->id, session()->getId(), session()->driver()->getHandler()))->toHaveCount(1);

    DB::statement('RESET ROLE');
    expect(DB::select('SELECT data::text AS data FROM audit.events WHERE actor_ref = ?', [$this->user->id]))
        ->toHaveCount(1)
        ->and(DB::scalar('SELECT data::text FROM audit.events WHERE actor_ref = ?', [$this->user->id]))->toBe('{"reason": "ended_by_owner"}');
});

it('cannot end someone else\'s session, or the current one', function () {
    DB::statement('RESET ROLE');
    $other = sessionsStaff('sessions2@gms.invalid');
    DB::statement('SET ROLE gms_staff');
    $othersHandle = sessionsElsewhere($other, 'synthetic-session-of-someone-else-000001');

    $this->actingAs($this->user);
    app(StaffSessionRegistry::class)->add($this->user->id, session()->getId());

    Livewire::test(MySessions::class)
        ->call('endSession', $othersHandle)
        ->call('endSession', StaffSessionRegistry::handle(session()->getId()));

    expect(session()->driver()->getHandler()->read('synthetic-session-of-someone-else-000001'))->not->toBe('')
        ->and(app(StaffSessionRegistry::class)->list($this->user->id, session()->getId(), session()->driver()->getHandler()))->toHaveCount(1);

    DB::statement('RESET ROLE');
    expect(DB::scalar('SELECT count(*) FROM audit.events'))->toBe(0);
});

it('ends all the person\'s other sessions at once, keeps the current one and other people\'s, and audits each (#753)', function () {
    DB::statement('RESET ROLE');
    $other = sessionsStaff('sessions3@gms.invalid');
    DB::statement('SET ROLE gms_staff');
    sessionsElsewhere($other, 'synthetic-session-of-someone-else-000002');

    $this->actingAs($this->user);
    app(StaffSessionRegistry::class)->add($this->user->id, session()->getId());
    sessionsElsewhere($this->user, 'synthetic-session-elsewhere-0000000000003');
    sessionsElsewhere($this->user, 'synthetic-session-elsewhere-0000000000004');

    $page = Livewire::test(MySessions::class);
    expect($page->html())->toContain('End all other sessions');
    $page->call('endOtherSessions')->assertNotified('Your other sessions have ended');

    $handler = session()->driver()->getHandler();
    expect($handler->read('synthetic-session-elsewhere-0000000000003'))->toBe('')
        ->and($handler->read('synthetic-session-elsewhere-0000000000004'))->toBe('')
        ->and($handler->read('synthetic-session-of-someone-else-000002'))->not->toBe('')
        ->and(array_column(app(StaffSessionRegistry::class)->list($this->user->id, session()->getId(), $handler), 'current'))->toBe([true])
        ->and(Livewire::test(MySessions::class)->html())->not->toContain('End all other sessions');

    DB::statement('RESET ROLE');
    expect(DB::select('SELECT data::text AS data FROM audit.events WHERE actor_ref = ?', [$this->user->id]))
        ->toHaveCount(2)
        ->and(DB::scalar('SELECT count(*) FROM audit.events WHERE actor_ref = ?', [$other->id]))->toBe(0);
});

it('says so, and audits nothing, when there is no other session to end', function () {
    $this->actingAs($this->user);
    app(StaffSessionRegistry::class)->add($this->user->id, session()->getId());

    Livewire::test(MySessions::class)->call('endOtherSessions')->assertNotified('You have no other sessions');

    DB::statement('RESET ROLE');
    expect(DB::scalar('SELECT count(*) FROM audit.events'))->toBe(0);
});

it('drops sessions that have gone from the list', function () {
    $this->actingAs($this->user);
    sessionsElsewhere($this->user, 'synthetic-session-signed-out-0000000001');
    session()->driver()->getHandler()->destroy('synthetic-session-signed-out-0000000001');

    expect(app(StaffSessionRegistry::class)->list($this->user->id, session()->getId(), session()->driver()->getHandler()))->toBe([]);
});

it('removes a session from the registry when the site ends it', function () {
    StaffSession::start(session()->driver());
    $this->actingAs($this->user)->get('/')->assertOk();
    $id = session()->getId();
    app(StaffSessionRegistry::class)->add($this->user->id, $id);

    DB::statement('RESET ROLE');
    DB::update('UPDATE access.staff_users SET locked_at = now() WHERE id = ?', [$this->user->id]);
    DB::statement('SET ROLE gms_staff');

    // The same session as before: a test request without the cookie would get a new one.
    $this->actingAs($this->user->refresh())
        ->withCookie((string) config('session.cookie'), $id)
        ->get('/')
        ->assertRedirect('/login');

    expect(app(StaffSessionRegistry::class)->list($this->user->id, 'none', session()->driver()->getHandler()))->toBe([]);
});
