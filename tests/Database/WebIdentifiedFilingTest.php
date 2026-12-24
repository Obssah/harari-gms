<?php

use App\Http\Controllers\Citizen\CitizenSignIn;
use App\Http\Controllers\Citizen\FilingWizard;
use App\Http\Controllers\Citizen\SignedInAccount;
use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Filing under the account's own name in the web wizard (screens A04, A05,
| A25; issue #886; Q148, Q258), as the citizen database role. Synthetic
| numbers and text only.
*/

const WIF_PIN = '492107';

const WIF_TEXT = 'Synthetic: the land office has not answered my letter for two months.';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');
});

afterEach(function () {
    DB::rollBack();
});

/** Reads as the owner, then goes back to gms_citizen. */
function wifAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** Signs in on the web with a right code; the account session token. */
function wifSignIn(): string
{
    test()->post('/en/sign-in', ['phone' => '+251911000701'])->assertRedirect(route('citizen.sign-in.code'));
    $challenge = session(CitizenSignIn::CHALLENGE)['id'];
    $row = wifAsOwner(fn (): mixed => DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]));
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];
    test()->post('/en/sign-in/code', ['code' => $code])->assertRedirect(route('citizen.account'));

    return session(SignedInAccount::SESSION)['token'];
}

/** Fills the steps other than how to be known, which a test sends first; a step takes its answer in any order. */
function wifRest(): void
{
    test()->post('/en/file/online/what', ['description' => WIF_TEXT, 'description_language' => 'en'])->assertRedirect('/en/file/online/kind');
    test()->post('/en/file/online/kind', ['category' => ''])->assertRedirect('/en/file/online/where');
    test()->post('/en/file/online/where', [])->assertRedirect('/en/file/online/review');
}

function wifSend(): TestResponse
{
    return test()->post('/en/file/online/send', ['pin' => WIF_PIN, 'pin_confirmation' => WIF_PIN, 'consent' => '1', 'send_key' => wifKey()]);
}

/** The key the last step gives its send form (A14; Q270). */
function wifKey(): string
{
    test()->get('/en/file/online/review');

    return (string) (session(FilingWizard::DRAFT)['send_key'] ?? '');
}

function wifCases(): int
{
    return (int) wifAsOwner(fn (): mixed => DB::scalar('SELECT count(*) FROM cases.cases'));
}

it('offers filing under the name only when signed in, with a way to sign in otherwise', function () {
    // How to be known comes after the story (ADR-0042).
    $this->post('/en/file/online/what', ['description' => WIF_TEXT, 'description_language' => 'en'])->assertRedirect('/en/file/online/kind');
    $this->post('/en/file/online/kind', ['category' => ''])->assertRedirect('/en/file/online/where');
    $this->post('/en/file/online/where', [])->assertRedirect('/en/file/online');

    $html = (string) $this->get('/en/file/online')->assertOk()->getContent();
    expect($html)->not->toContain('value="identified"')
        ->and($html)->toContain('data-filing="sign-in"')
        ->and($html)->toContain('href="'.route('citizen.sign-in').'"');

    // Choosing it anyway is refused, and nothing is kept.
    $this->post('/en/file/online', ['mode' => 'identified'])->assertRedirect();
    expect(session(FilingWizard::DRAFT))->not->toHaveKey('mode')
        ->and((string) $this->get('/en/file/online')->getContent())->toContain(e(__('filing.how.signed_out')));

    wifSignIn();
    $html = (string) $this->get('/en/file/online')->assertOk()->getContent();
    expect($html)->toContain('<input type="radio" name="mode" value="identified" required')
        ->and($html)->not->toContain('data-filing="sign-in"')
        ->and($html)->toContain(e(__('filing.how.mode.identified.signed_in')));
});

it('files under the account: the case is identified, in My grievances, and opens on the case page', function () {
    wifSignIn();
    $this->get('/en/account')->assertOk()->assertSee('href="'.route('citizen.filing.what').'"', false);

    $this->post('/en/file/online', ['mode' => 'identified'])->assertRedirect('/en/file/online/what');
    wifRest();
    expect((string) $this->get('/en/file/online/review')->getContent())->toContain(e(__('filing.how.mode.identified')));

    wifSend()->assertRedirect(route('citizen.filing.receipt'));
    $filed = session(FilingWizard::FILED);
    expect($filed['account'])->toBeTrue();

    $case = wifAsOwner(fn (): mixed => DB::selectOne('SELECT identity_mode, filer_ref, channel FROM cases.cases WHERE id = ?', [$filed['case_id']]));
    expect($case->identity_mode)->toBe('identified')
        ->and($case->filer_ref)->not->toBeNull()
        ->and($case->channel)->toBe('web');

    $receipt = (string) $this->get('/en/file/online/receipt')->assertOk()->getContent();
    expect($receipt)->toContain('data-filing="account"')
        ->and($receipt)->toContain('href="'.route('citizen.account').'"');

    expect((string) $this->get('/en/account')->getContent())->toContain($filed['reference']);
    expect((string) $this->get('/en/track/case')->assertOk()->getContent())->toContain($filed['reference']);
});

it('sends back to how to be known, keeping the draft, when the sign-in ended before sending', function () {
    $token = wifSignIn();
    $this->post('/en/file/online', ['mode' => 'identified']);
    wifRest();
    $before = wifCases();

    $this->withToken($token)->postJson('/api/v1/sign-out')->assertSuccessful();
    $this->flushHeaders();

    wifSend()->assertRedirect(route('citizen.filing.how'));
    expect(wifCases())->toBe($before)
        ->and(session(FilingWizard::DRAFT)['description'])->toBe(WIF_TEXT)
        ->and(session()->has(FilingWizard::FILED))->toBeFalse();
    $html = (string) $this->get('/en/file/online')->getContent();
    expect($html)->toContain(e(__('filing.how.signed_out')))
        ->and($html)->not->toContain('value="identified"');
});

it('keeps an anonymous filing out of the account while signed in', function () {
    wifSignIn();
    $this->post('/en/file/online', ['mode' => 'anonymous'])->assertRedirect('/en/file/online/what');
    wifRest();

    wifSend()->assertRedirect(route('citizen.filing.receipt'));
    $filed = session(FilingWizard::FILED);
    $case = wifAsOwner(fn (): mixed => DB::selectOne('SELECT identity_mode, filer_ref FROM cases.cases WHERE id = ?', [$filed['case_id']]));

    expect($case->identity_mode)->toBe('anonymous')
        ->and($case->filer_ref)->toBeNull()
        ->and($filed)->not->toHaveKey('account')
        ->and((string) $this->get('/en/file/online/receipt')->getContent())->not->toContain('data-filing="account"')
        ->and((string) $this->get('/en/account')->getContent())->toContain('data-account="none"');
});
