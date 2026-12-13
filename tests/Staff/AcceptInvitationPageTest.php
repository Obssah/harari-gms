<?php

use App\Actions\Access\StaffAccountRequests;
use App\Filament\Auth\AcceptInvitation;
use App\Models\StaffUser;
use App\Support\Crypto\VaultCipher;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
| The invitation page (ADR-0033; Q226; issue #797): /invitation/{token} on
| the staff site, before any sign-in. The joiner chooses their own
| password with the link the sender e-mailed them. The account and its
| invitation are made as on the account requests page, by the test
| superuser; the page itself runs as gms_staff with nobody signed in.
| Synthetic names, addresses and passwords only.
*/

const AIP_PASSWORD = 'quiet river behind the old gate';

/** An administrator across the region, made by the test superuser. */
function aipAdmin(string $name): StaffUser
{
    $id = test()->staff($name);
    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, granted_by, approved_by, valid_from)
         VALUES (?, 'administrator', 'region', ?, ?, now() - interval '1 day')",
        [$id, test()->granter, test()->approver],
    );

    return StaffUser::query()->findOrFail($id);
}

/** Asks for and approves an account; returns the new account's id. */
function aipInvite(string $email): string
{
    $asker = aipAdmin('Synthetic Aip Asker '.$email);
    $decider = aipAdmin('Synthetic Aip Decider '.$email);
    $requests = app(StaffAccountRequests::class);
    test()->stepUp($asker->id, StaffAccountRequests::REQUEST_STEP_UP, null);
    $request = $requests->request($asker, 'Synthetic Joining Officer', $email, 'Synthetic: joins the Jugol office.', null);
    test()->stepUp($decider->id, StaffAccountRequests::APPROVE_STEP_UP, null);

    return (string) $requests->decide($decider, $request, true, null, null);
}

/** The link's token, opened from the sealed copy as the sender would. */
function aipToken(string $staffId): string
{
    $row = DB::selectOne('SELECT wrapped_dek, contact_enc, token_enc FROM access.staff_invitations WHERE staff_user_id = ?', [$staffId]);

    return (string) app(VaultCipher::class)->open($row->wrapped_dek, ['contact_enc' => $row->contact_enc, 'token_enc' => $row->token_enc],
        VaultCipher::CONTACT_KEK, 'access.staff_invitations')['token_enc'];
}

/** Runs $callback as the test superuser, then goes back to gms_staff. */
function aipOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');

    try {
        return $callback();
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/** @return array{hash: ?string, used: bool, events: list<string>} */
function aipState(string $staffId): array
{
    return aipOwner(fn (): array => [
        'hash' => DB::scalar('SELECT password_hash FROM access.staff_users WHERE id = ?', [$staffId]),
        'used' => (bool) DB::scalar('SELECT used_at IS NOT NULL FROM access.staff_invitations WHERE staff_user_id = ?', [$staffId]),
        'events' => array_map(fn (object $e): string => $e->action, DB::select(
            "SELECT action FROM audit.events WHERE action = 'auth.invitation_used' AND actor_ref = ? ORDER BY id", [$staffId],
        )),
    ]);
}

/** @return list<string> the titles of every notification sent so far */
function aipNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): string => (string) $n->getTitle())->values()->all();
}

beforeEach(function () {
    $this->granter = $this->staff('Granter Aip');
    $this->approver = $this->staff('Approver Aip');
    $this->joiner = aipInvite('joining.aip@gms.invalid');
    $this->token = aipToken($this->joiner);
    Filament::setCurrentPanel(Filament::getPanel('staff'));
    DB::statement('SET ROLE gms_staff');
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('opens the page to someone not signed in, with no store and no referrer, and refuses a malformed link', function () {
    $response = $this->get('/invitation/'.$this->token)->assertOk()
        ->assertSee('Choose your password')
        ->assertSee('Set my password')
        ->assertDontSeeText($this->token);

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer');
    foreach (['too-short', $this->token.'x', substr($this->token, 1).'!'] as $malformed) {
        $refused = $this->get('/invitation/'.$malformed)->assertNotFound();
        expect((string) $refused->headers->get('Cache-Control'))->toContain('no-store');
    }
});

it('sets the password once, sends the joiner to sign in, and audits the use', function () {
    Livewire::test(AcceptInvitation::class, ['token' => $this->token])
        ->set('password', AIP_PASSWORD)
        ->set('passwordConfirmation', AIP_PASSWORD)
        ->call('accept')
        ->assertHasNoErrors()
        ->assertRedirect(Filament::getLoginUrl());
    $state = aipState($this->joiner);

    expect(aipNotices())->toBe(['Your password is set.'])
        ->and(Hash::check(AIP_PASSWORD, (string) $state['hash']))->toBeTrue()
        ->and($state['used'])->toBeTrue()
        ->and($state['events'])->toBe(['auth.invitation_used']);

    Livewire::test(AcceptInvitation::class, ['token' => $this->token])
        ->set('password', AIP_PASSWORD.' again')
        ->set('passwordConfirmation', AIP_PASSWORD.' again')
        ->call('accept')
        ->assertNoRedirect();

    expect(aipNotices())->toBe(['This invitation link cannot be used.'])
        ->and(Hash::check(AIP_PASSWORD, (string) aipState($this->joiner)['hash']))->toBeTrue();
});

it('keeps the link for another try when the password is weak, breached or typed differently', function (string $password, string $again) {
    Livewire::test(AcceptInvitation::class, ['token' => $this->token])
        ->set('password', $password)
        ->set('passwordConfirmation', $again)
        ->call('accept')
        ->assertHasErrors(['password'])
        ->assertSet('password', '')
        ->assertNoRedirect();

    expect(aipState($this->joiner))->toBe(['hash' => null, 'used' => false, 'events' => []]);
})->with([
    'too short' => ['short1', 'short1'],
    'breached' => ['password123', 'password123'],
    'typed differently' => [AIP_PASSWORD, AIP_PASSWORD.'!'],
]);

it('gives one answer for an unknown link and an expired one, and changes nothing', function () {
    $unknown = str_repeat('A', 43);
    Livewire::test(AcceptInvitation::class, ['token' => $unknown])
        ->set('password', AIP_PASSWORD)
        ->set('passwordConfirmation', AIP_PASSWORD)
        ->call('accept')
        ->assertNoRedirect()
        ->assertSet('password', '');

    aipOwner(fn () => DB::update(
        "UPDATE access.staff_invitations SET created_at = created_at - interval '25 hours', expires_at = expires_at - interval '25 hours' WHERE staff_user_id = ?",
        [$this->joiner],
    ));
    Livewire::test(AcceptInvitation::class, ['token' => $this->token])
        ->set('password', AIP_PASSWORD)
        ->set('passwordConfirmation', AIP_PASSWORD)
        ->call('accept')
        ->assertNoRedirect();

    expect(aipNotices())->toBe(['This invitation link cannot be used.', 'This invitation link cannot be used.'])
        ->and(aipState($this->joiner))->toBe(['hash' => null, 'used' => false, 'events' => []]);
});

it('stops after five tries a minute', function () {
    // The wait is counted in whole seconds from now, so the clock stands still.
    $this->freezeTime();
    $page = Livewire::test(AcceptInvitation::class, ['token' => str_repeat('B', 43)]);
    foreach (range(1, 6) as $try) {
        $page->set('password', AIP_PASSWORD)->set('passwordConfirmation', AIP_PASSWORD)->call('accept');
    }
    $notices = aipNotices();

    expect(array_count_values($notices))->toBe(['This invitation link cannot be used.' => 5, 'Too many tries. Wait 60 seconds.' => 1]);
});

it('keeps the token from the browser: the page state cannot change it', function () {
    Livewire::test(AcceptInvitation::class, ['token' => $this->token])
        ->set('token', str_repeat('C', 43));
})->throws(CannotUpdateLockedPropertyException::class);
