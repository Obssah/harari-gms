<?php

use App\Http\Controllers\Citizen\CitizenSignIn;
use App\Http\Controllers\Citizen\SignedInAccount;
use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;

/*
| The name on the account and its sign-ins on the citizen site (screens
| A25, A26; issue #890; Q151, Q147, Q260), as the citizen database role.
| Synthetic numbers and names only.
*/

const ACD_PHONE = '+251911000801';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Signs in on the web with a right code; the account session token. */
function acdSignIn(): string
{
    test()->post('/en/sign-in', ['phone' => ACD_PHONE])->assertRedirect(route('citizen.sign-in.code'));
    $challenge = session(CitizenSignIn::CHALLENGE)['id'];
    DB::statement('RESET ROLE');
    $row = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);
    DB::statement('SET LOCAL ROLE gms_citizen');
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];
    test()->post('/en/sign-in/code', ['code' => $code])->assertRedirect(route('citizen.account'));

    return session(SignedInAccount::SESSION)['token'];
}

/** A second sign-in of the same account, as the app would make it: its token. */
function acdAppSignIn(): string
{
    $challenge = test()->postJson('/api/v1/sign-in/phone?lang=en', ['phone' => ACD_PHONE])->assertAccepted()->json('challenge_id');
    DB::statement('RESET ROLE');
    $row = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);
    DB::statement('SET LOCAL ROLE gms_citizen');
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];

    return (string) test()->postJson('/api/v1/sign-in/phone/verify?lang=en', ['challenge_id' => $challenge, 'code' => $code])->assertOk()->json('session');
}

it('sends the signed-out to the sign-in', function () {
    $this->get('/en/account/details')->assertRedirect(route('citizen.sign-in'));
    $this->post('/en/account/name', ['name' => 'Synthetic Name'])->assertRedirect(route('citizen.sign-in'));
    $this->post('/en/account/sign-ins/'.DB::scalar('SELECT uuidv7()').'/end')->assertRedirect(route('citizen.sign-in'));
});

it('shows no name at first, then sets, changes and removes it, as the API sees it', function () {
    $token = acdSignIn();
    $this->get('/en/account')->assertOk()->assertSee('href="'.route('citizen.account.details').'"', false);

    $page = (string) $this->get('/en/account/details')->assertOk()->getContent();
    expect($page)->toContain('data-account="no-name"')
        ->and($page)->not->toContain('data-account="clear-name"')
        ->and($page)->not->toContain($token)
        ->and($page)->not->toContain('911000801');

    $this->post('/en/account/name', ['name' => '  Synthetic Citizen One  '])->assertRedirect(route('citizen.account.details').'#name');
    $page = (string) $this->get('/en/account/details')->getContent();
    expect($page)->toContain('value="Synthetic Citizen One"')
        ->and($page)->toContain(e(__('account.details.name_saved')))
        ->and($page)->toContain('data-account="clear-name"');
    $this->withToken($token)->getJson('/api/v1/account/name')->assertExactJson(['name' => 'Synthetic Citizen One']);
    $this->flushHeaders();

    $this->post('/en/account/name', ['name' => 'Synthetic Citizen One', 'clear' => '1'])->assertRedirect(route('citizen.account.details').'#name');
    expect((string) $this->get('/en/account/details')->getContent())->toContain('data-account="no-name"')
        ->toContain(e(__('account.details.name_cleared')));
    $this->withToken($token)->getJson('/api/v1/account/name')->assertExactJson(['name' => null]);
});

it('refuses a name too long, keeping the old one', function (string $name) {
    $token = acdSignIn();
    $this->post('/en/account/name', ['name' => 'Synthetic Kept']);

    $this->post('/en/account/name', ['name' => $name])->assertRedirect(route('citizen.account.details').'#name');

    expect((string) $this->get('/en/account/details')->getContent())->toContain(e(__('account.details.name_invalid')));
    $this->withToken($token)->getJson('/api/v1/account/name')->assertExactJson(['name' => 'Synthetic Kept']);
})->with([
    'too long' => [str_repeat('a', 101)],
]);

it('takes a control character out at the door and keeps the rest of the name (issue #1048)', function () {
    $token = acdSignIn();

    $this->post('/en/account/name', ['name' => "Synthetic\u{0007}Name"])->assertRedirect(route('citizen.account.details').'#name');

    $this->withToken($token)->getJson('/api/v1/account/name')->assertExactJson(['name' => 'SyntheticName']);
});

it('lists the sign-ins, this browser marked, and ends another one', function () {
    $web = acdSignIn();
    $app = acdAppSignIn();

    $page = (string) $this->get('/en/account/details')->assertOk()->getContent();
    expect(substr_count($page, 'data-sign-in="current"'))->toBe(1)
        ->and(substr_count($page, 'data-sign-in="other"'))->toBe(1)
        ->and(substr_count($page, 'account/sign-ins/'))->toBe(1);

    $other = collect($this->withToken($web)->getJson('/api/v1/account/sign-ins')->json('sign_ins'))->firstWhere('current', false)['id'];
    $current = collect($this->withToken($web)->getJson('/api/v1/account/sign-ins')->json('sign_ins'))->firstWhere('current', true)['id'];
    $this->flushHeaders();

    $this->post("/en/account/sign-ins/{$other}/end")->assertRedirect(route('citizen.account.details').'#sign-ins');
    expect((string) $this->get('/en/account/details')->getContent())->toContain(e(__('account.details.ended')))
        ->not->toContain('data-sign-in="other"');
    $this->withToken($app)->getJson('/api/v1/account/name')->assertUnauthorized();
    $this->flushHeaders();

    // This browser's own sign-in is not ended from the list: that is "Sign out".
    $this->post("/en/account/sign-ins/{$current}/end")->assertRedirect(route('citizen.account.details').'#sign-ins');
    $this->get('/en/account/details')->assertOk();

    // One already ended, or not the account's, is said to be ended already.
    $this->post("/en/account/sign-ins/{$other}/end");
    expect((string) $this->get('/en/account/details')->getContent())->toContain(e(__('account.details.not_found')));
});
