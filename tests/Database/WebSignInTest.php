<?php

use App\Http\Controllers\Citizen\CitizenSignIn;
use App\Http\Controllers\Citizen\SignedInAccount;
use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;

/*
| Sign in with a phone code and My grievances on the citizen site
| (screens A05, A25; issue #884; Q145, Q147, Q149, Q257), as the citizen
| database role. The rules are the API's. Synthetic numbers and text only.
*/

const WSI_PHONE = '+251911000601';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** The code of the challenge held in the session, opened as the sender would. */
function wsiCode(): string
{
    $challenge = session(CitizenSignIn::CHALLENGE)['id'];
    DB::statement('RESET ROLE');
    $row = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    return app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];
}

/** Signs in on the web with a right code; the session token the session holds. */
function wsiSignIn(string $phone = WSI_PHONE): string
{
    test()->post('/en/sign-in', ['phone' => $phone])->assertRedirect(route('citizen.sign-in.code'));
    test()->post('/en/sign-in/code', ['code' => wsiCode()])->assertRedirect(route('citizen.account'));

    return session(SignedInAccount::SESSION)['token'];
}

/** Files an identified case on the API with the account's token; its id and reference. */
function wsiFile(string $token): array
{
    $filed = test()->withToken($token)->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic: the road office has not answered for two months.',
        'description_language' => 'en',
        'pin' => '492107',
        'identified' => true,
    ])->assertCreated();
    test()->flushHeaders();

    return [(string) $filed->json('case_id'), (string) $filed->json('reference')];
}

it('shows the phone form, and sends the signed-out to it', function () {
    $page = (string) $this->get('/en/sign-in')->assertOk()->getContent();

    expect($page)->toContain('data-account="phone-form"')
        ->and($page)->toContain('name="phone"')
        ->and($page)->not->toContain('data-proof-of-work');
    $this->get('/en/account')->assertRedirect(route('citizen.sign-in'));
    $this->get('/en/sign-in/code')->assertRedirect(route('citizen.sign-in'));
});

it('stands a gate of Harar beside the sign-in card in place of the drawing (ADR-0045; issue #1137)', function () {
    $page = (string) $this->get('/am/sign-in')->assertOk()->getContent();

    expect($page)->toContain('<div class="auth-side" data-account="side">')
        ->and($page)->not->toContain('class="card-art')
        ->and($page)->not->toContain('class="card-icon"')
        ->and($page)->not->toMatch('/\sstyle="/');
});

it('signs in with the right code, keeps only the token in the session, and lists the identified cases', function () {
    $token = wsiSignIn();
    [$case, $reference] = wsiFile($token);

    $held = json_encode(session()->all(), JSON_THROW_ON_ERROR);
    expect($held)->not->toContain('0911000601')->not->toContain('911000601')
        ->and(session()->has(CitizenSignIn::CHALLENGE))->toBeFalse();

    $proof = (string) $this->withToken($token)->getJson('/api/v1/account/cases?lang=en')->json('cases.0.proof');
    $this->flushHeaders();

    $page = (string) $this->get('/en/account')->assertOk()->getContent();
    expect($proof)->toStartWith('a.')
        ->and($page)->toContain('data-account="cases"')
        ->and($page)->toContain($reference)
        ->and($page)->toContain(e(__('track.stage.received')))
        ->and($page)->toContain('action="'.e(route('citizen.account.open', ['case' => $case])).'"')
        ->and($page)->not->toContain($proof)
        ->and($page)->not->toContain('data-account="failed-tries"');

    // A signed-in visit to the sign-in page goes to My grievances.
    $this->get('/en/sign-in')->assertRedirect(route('citizen.account'));

    // Opening one shows its case page with the account proof.
    $this->post('/en/account/cases/'.$case)->assertRedirect(route('citizen.track.case'));
    expect((string) $this->get('/en/track/case')->assertOk()->getContent())->toContain($reference);
});

it('says there is none for an account with no identified case', function () {
    wsiSignIn();

    expect((string) $this->get('/en/account')->assertOk()->getContent())->toContain('data-account="none"');
});

it('opens no case that is not the account\'s', function () {
    wsiSignIn();
    $other = (string) DB::scalar('SELECT uuidv7()');

    $this->post('/en/account/cases/'.$other)->assertRedirect(route('citizen.account'));
    expect(session()->has('citizen_track'))->toBeFalse();
});

it('asks again for a number that is not one, or none, without putting it back', function (string $phone, string $error) {
    $this->post('/en/sign-in', ['phone' => $phone])->assertRedirect(route('citizen.sign-in'));

    $page = (string) $this->get('/en/sign-in')->assertOk()->getContent();
    expect($page)->toContain(e(__($error)))
        ->and(session()->has(CitizenSignIn::CHALLENGE))->toBeFalse();
    if (trim($phone) !== '') {
        expect($page)->not->toContain(e($phone));
    }
})->with([
    'none' => ['  ', 'account.sign_in.phone_needed'],
    'a foreign number' => ['+12025550123', 'account.phone.invalid'],
    'an email address' => ['filer.one@example.invalid', 'account.phone.invalid'],
]);

it('asks again after a wrong code, then warns of the wrong tries once signed in', function () {
    $this->post('/en/sign-in', ['phone' => WSI_PHONE])->assertRedirect(route('citizen.sign-in.code'));
    $code = wsiCode();
    $wrong = sprintf('%06d', ((int) $code + 1) % 1_000_000);

    $this->post('/en/sign-in/code', ['code' => $wrong])->assertRedirect(route('citizen.sign-in.code'));
    expect((string) $this->get('/en/sign-in/code')->assertOk()->getContent())->toContain(e(__('api.sign_in.wrong_code')));

    $this->post('/en/sign-in/code', ['code' => '12'])->assertRedirect(route('citizen.sign-in.code'));
    expect((string) $this->get('/en/sign-in/code')->getContent())->toContain(e(__('api.sign_in.code')));

    $this->post('/en/sign-in/code', ['code' => $code])->assertRedirect(route('citizen.account'));
    expect((string) $this->get('/en/account')->assertOk()->getContent())->toContain('data-account="failed-tries"');
});

it('sends back to the phone form once the code can no longer be used', function () {
    $this->post('/en/sign-in', ['phone' => WSI_PHONE]);
    $this->travel(CitizenSignIn::CODE_SECONDS + 1)->seconds();

    $this->post('/en/sign-in/code', ['code' => '123456'])->assertRedirect(route('citizen.sign-in'));
    expect((string) $this->get('/en/sign-in')->getContent())->toContain(e(__('api.sign_in.code_ended')));
});

it('signs out: the sign-in ends in the database, and the cases it opened are forgotten', function () {
    $token = wsiSignIn();
    [$case] = wsiFile($token);
    $this->post('/en/account/cases/'.$case);

    $this->post('/en/sign-out')->assertRedirect(route('citizen.sign-in'))
        ->assertHeader('Clear-Site-Data', '"cache"');

    expect(session()->has(SignedInAccount::SESSION))->toBeFalse()
        ->and(session()->has('citizen_track'))->toBeFalse();
    $this->withToken($token)->getJson('/api/v1/account/cases')->assertUnauthorized();
    $this->flushHeaders();
    $this->get('/en/account')->assertRedirect(route('citizen.sign-in'));
});

it('forgets a sign-in ended elsewhere', function () {
    $token = wsiSignIn();
    $this->withToken($token)->postJson('/api/v1/sign-out')->assertSuccessful();
    $this->flushHeaders();

    $this->get('/en/account')->assertRedirect(route('citizen.sign-in'));
    expect(session()->has(SignedInAccount::SESSION))->toBeFalse();
});

it('asks for the proof-of-work check when it is on, and sends no code without it', function () {
    config(['gms.proof_of_work.mode' => 'always']);

    $this->post('/en/sign-in', ['phone' => WSI_PHONE])->assertRedirect(route('citizen.sign-in'));

    expect(session()->has(CitizenSignIn::CHALLENGE))->toBeFalse()
        ->and((string) $this->get('/en/sign-in')->getContent())->toContain('data-proof-of-work');
});
