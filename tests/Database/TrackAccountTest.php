<?php

use App\Actions\Citizen\AccountSessions;
use App\Http\Controllers\Citizen\CitizenSignIn;
use App\Http\Controllers\Citizen\SignedInAccount;
use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;

/*
| Putting a tracked anonymous grievance under the signed-in account on the
| web (screen A23; issue #892; Q158, Q261), as the citizen database role.
| Synthetic numbers and text only.
*/

const TAC_PIN = '583920';

beforeEach(function () {
    config(['gms.proof_of_work.mode' => 'off']);

    // Every request runs as gms_citizen, in one savepoint per test.
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic test complaint about a water connection.',
        'description_language' => 'en',
        'pin' => TAC_PIN,
    ])->assertCreated();
    $this->flushHeaders();

    $this->case = (string) $filed->json('case_id');
    $this->post('/en/track', ['receipt' => $filed->json('receipt'), 'pin' => TAC_PIN])->assertRedirect('/en/track/case');
});

afterEach(function () {
    DB::rollBack();
});

/** Runs $callback as the owner, then back to gms_citizen. */
function tacAsOwner(Closure $callback): mixed
{
    DB::statement('RESET ROLE');
    try {
        return $callback();
    } finally {
        DB::statement('SET LOCAL ROLE gms_citizen');
    }
}

/** Signs in on the web with a right code; the account's id. */
function tacSignIn(): string
{
    test()->post('/en/sign-in', ['phone' => '+251911000702'])->assertRedirect(route('citizen.sign-in.code'));
    $challenge = session(CitizenSignIn::CHALLENGE)['id'];
    $row = tacAsOwner(fn (): mixed => DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]));
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];
    test()->post('/en/sign-in/code', ['code' => $code])->assertRedirect(route('citizen.account'));
    $hash = AccountSessions::hash(session(SignedInAccount::SESSION)['token']);

    return (string) tacAsOwner(fn (): mixed => DB::scalar('SELECT account_id FROM identity.citizen_sign_ins WHERE token_hash = ?', [$hash]));
}

/** The case's identity as stored, read as the owner. */
function tacStored(): object
{
    return tacAsOwner(fn (): object => DB::selectOne('SELECT identity_mode, filer_ref FROM cases.cases WHERE id = ?', [test()->case]));
}

function tacSend(array $data): string
{
    test()->post('/en/track/case/'.test()->case.'/account', $data)
        ->assertRedirect(url('/en/track/case').'#identity-'.test()->case);

    return (string) test()->get('/en/track/case')->assertOk()->getContent();
}

it('offers a signed-out filer only a way to sign in', function () {
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('data-identity="sign-in"')
        ->and($html)->toContain('href="'.route('citizen.sign-in').'"')
        ->and($html)->not->toContain('data-identity="account-form"')
        // Sealing the name stays on offer.
        ->and($html)->toContain('data-identity="form"');
});

it('sends a signed-out filer who posts anyway to sign in, changing nothing', function () {
    $this->post('/en/track/case/'.$this->case.'/account', ['understood' => '1'])
        ->assertRedirect(route('citizen.sign-in'));

    expect(tacStored())->identity_mode->toBe('anonymous')->filer_ref->toBeNull();
});

it('offers a signed-in filer the account form, saying it is one-way', function () {
    tacSignIn();
    $html = (string) $this->get('/en/track/case')->assertOk()->getContent();

    expect($html)->toContain('data-identity="account-form"')
        ->and($html)->toContain('action="'.route('citizen.track.account', ['case' => $this->case]).'"')
        ->and($html)->toContain(e(__('track.identity.account_understood', [], 'en')))
        ->and($html)->not->toContain('data-identity="sign-in"');
});

it('asks for the tick, showing the error at the account form only', function () {
    tacSignIn();
    $html = tacSend([]);

    $message = e(__('track.identity.confirm_needed', [], 'en'));
    expect($html)->toContain('<p class="error" role="alert">'.$message.'</p>')
        ->and($html)->not->toContain('id="identity-'.$this->case.'-error"')
        ->and(tacStored())->identity_mode->toBe('anonymous');
});

it('puts the case under the account, in My grievances, and offers nothing more', function () {
    $account = tacSignIn();
    $html = tacSend(['understood' => '1']);

    expect(tacStored())->identity_mode->toBe('identified')->filer_ref->toBe($account)
        ->and($html)->toContain('data-identity="account-added"')
        ->and($html)->not->toContain('data-identity="account-form"')
        ->and($html)->not->toContain('data-identity="form"');

    $reference = tacAsOwner(fn (): mixed => DB::scalar('SELECT reference FROM cases.cases WHERE id = ?', [$this->case]));
    expect((string) $this->get('/en/account')->assertOk()->getContent())->toContain((string) $reference);

    // Next time, nothing to show: the case is no longer anonymous.
    expect((string) $this->get('/en/track/case')->getContent())->not->toContain('data-case="identity"');
});

it('says so when the case closed in the meantime', function () {
    tacSignIn();
    tacAsOwner(function (): void {
        DB::select("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET state = 'closed', closure_reason = 'resolved', closed_at = now(), state_changed_at = now() WHERE id = ?", [$this->case]);
        DB::select("SELECT set_config('app.in_transition', 'off', true)");
    });

    $html = tacSend(['understood' => '1']);
    expect($html)->toContain('data-identity="error"')
        ->and($html)->toContain(e(__('track.identity.closed', [], 'en')))
        ->and(tacStored())->identity_mode->toBe('anonymous');
});

it('takes nothing for a case this session has not opened', function () {
    tacSignIn();
    $this->post('/en/track/case/00000000-0000-7000-8000-00000000f0f3/account', ['understood' => '1'])
        ->assertRedirect(url('/en/track/case'));

    expect(tacStored())->identity_mode->toBe('anonymous');
});
