<?php

use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Identified filing and My grievances on /api/v1 (issue #380; A25; Q148,
| Q149), answered as the citizen database role. Synthetic numbers and text
| only.
*/

const IAP_PHONE = '+251911000501';
const IAP_OTHER = '+251711000502';

/** Runs $callback as gms_citizen, rolled back at the end. */
function iapAsCitizen(Closure $callback): mixed
{
    return test()->asRole('gms_citizen', null, $callback);
}

/** Signs $phone in on the API with a right code: the session token. */
function iapSignIn(string $phone): string
{
    $challenge = test()->postJson('/api/v1/sign-in/phone?lang=en', ['phone' => $phone])->assertAccepted()->json('challenge_id');

    DB::statement('SET LOCAL ROLE NONE');
    $row = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);
    DB::statement('SET LOCAL ROLE gms_citizen');
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];

    return test()->postJson('/api/v1/sign-in/phone/verify?lang=en', ['challenge_id' => $challenge, 'code' => $code])->assertOk()->json('session');
}

function iapFile(?string $token, array $body = []): TestResponse
{
    $request = $token === null ? test() : test()->withToken($token);

    return $request->postJson('/api/v1/cases?lang=en', array_merge([
        'description' => 'Synthetic: the road office has not answered for two months.',
        'description_language' => 'en',
        'pin' => '492107',
        'identified' => true,
    ], $body));
}

/** The case as the owner sees it. */
function iapCase(string $caseId): object
{
    DB::statement('SET LOCAL ROLE NONE');
    $row = DB::selectOne('SELECT identity_mode, filer_ref, channel FROM cases.cases WHERE id = ?', [$caseId]);
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $row;
}

function iapLatestAccount(): string
{
    DB::statement('SET LOCAL ROLE NONE');
    $id = (string) DB::scalar('SELECT a.id FROM identity.citizen_sign_ins s JOIN identity.citizen_accounts a ON a.id = s.account_id ORDER BY s.created_at DESC LIMIT 1');
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $id;
}

function iapCaseCount(): int
{
    DB::statement('SET LOCAL ROLE NONE');
    $n = (int) DB::scalar('SELECT count(*) FROM cases.cases');
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $n;
}

it('files an identified case with the session as a bearer token, and opens it with the account proof', function () {
    iapAsCitizen(function () {
        $token = iapSignIn(IAP_PHONE);
        $account = iapLatestAccount();

        $filed = iapFile($token);
        $filed->assertCreated()->assertJsonStructure(['case_id', 'reference', 'receipt', 'notice_tag', 'proof', 'proof_expires_at']);
        $case = iapCase($filed->json('case_id'));

        expect($filed->json('proof'))->toStartWith('a.')
            ->and($filed->headers->get('Cache-Control'))->toContain('no-store')
            ->and($case->identity_mode)->toBe('identified')
            ->and($case->filer_ref)->toBe($account)
            ->and($case->channel)->toBe('app');

        $this->withToken($filed->json('proof'))->getJson("/api/v1/cases/{$filed->json('case_id')}")
            ->assertOk()->assertJsonPath('reference', $filed->json('reference'));
        $this->postJson('/api/v1/receipts/open', ['receipt' => $filed->json('receipt'), 'pin' => '492107'])
            ->assertOk()->assertJsonPath('cases.0.case_id', $filed->json('case_id'));
    });
});

it('files no identified case without a live sign-in', function () {
    iapAsCitizen(function () {
        $token = iapSignIn(IAP_PHONE);
        $this->withToken($token)->postJson('/api/v1/sign-out')->assertNoContent();

        $refused = iapFile(null)->assertUnauthorized()->assertJsonPath('message', __('api.account.signed_out', [], 'en'));
        expect($refused->headers->get('Cache-Control'))->toContain('no-store');
        iapFile($token)->assertUnauthorized();
        iapFile('not-a-token')->assertUnauthorized();

        expect(iapCaseCount())->toBe(0);
    });
});

it('files anonymously unless identified is asked for, even when signed in', function () {
    iapAsCitizen(function () {
        $token = iapSignIn(IAP_PHONE);

        $filed = iapFile($token, ['identified' => false])->assertCreated();

        expect($filed->json('proof'))->toStartWith('r.')
            ->and(iapCase($filed->json('case_id'))->identity_mode)->toBe('anonymous');
    });
});

it('refuses an identified filing with a confidential part, and an identified that is not a boolean', function () {
    iapAsCitizen(function () {
        $token = iapSignIn(IAP_PHONE);

        iapFile($token, ['confidential' => ['name' => 'Synthetic Name']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.identified.0', __('api.filing.identified_or_confidential', [], 'en'));
        iapFile($token, ['identified' => 'yes'])->assertUnprocessable()->assertJsonValidationErrors('identified');

        expect(iapCaseCount())->toBe(0);
    });
});

it('lists the account\'s own identified cases, newest first, each with a proof for the case routes', function () {
    iapAsCitizen(function () {
        $mine = iapSignIn(IAP_PHONE);
        $other = iapSignIn(IAP_OTHER);

        $first = iapFile($mine)->assertCreated();
        $second = iapFile($mine, ['description' => 'Synthetic: a second complaint about the same office.'])->assertCreated();
        iapFile($mine, ['identified' => false])->assertCreated();
        iapFile($other)->assertCreated();

        DB::statement('SET LOCAL ROLE NONE');
        DB::update("UPDATE cases.cases SET created_at = created_at - interval '1 day' WHERE id = ?", [$first->json('case_id')]);
        DB::statement('SET LOCAL ROLE gms_citizen');

        $list = $this->withToken($mine)->getJson('/api/v1/account/cases?lang=en');
        $list->assertOk();
        $cases = $list->json('cases');

        expect(array_column($cases, 'case_id'))->toBe([$second->json('case_id'), $first->json('case_id')])
            ->and(array_keys($cases[0]))->toBe(['case_id', 'reference', 'public_stage', 'filed_at', 'proof', 'proof_expires_at'])
            ->and($cases[0]['reference'])->toBe($second->json('reference'))
            ->and($cases[0]['public_stage'])->toBe('received')
            ->and($list->headers->get('Cache-Control'))->toContain('no-store');

        $this->withToken($cases[1]['proof'])->getJson("/api/v1/cases/{$first->json('case_id')}")
            ->assertOk()->assertJsonPath('reference', $first->json('reference'));
        $this->withToken($cases[1]['proof'])->getJson("/api/v1/cases/{$second->json('case_id')}")->assertNotFound();
    });
});

it('lists nothing without a live sign-in', function () {
    iapAsCitizen(function () {
        $token = iapSignIn(IAP_PHONE);
        iapFile($token)->assertCreated();
        $this->withToken($token)->postJson('/api/v1/sign-out')->assertNoContent();

        $this->withToken($token)->getJson('/api/v1/account/cases?lang=en')
            ->assertUnauthorized()->assertJsonPath('message', __('api.account.signed_out', [], 'en'));
        $this->getJson('/api/v1/account/cases')->assertUnauthorized();
        $this->withToken('not-a-token')->getJson('/api/v1/account/cases')->assertUnauthorized();
    });
});
