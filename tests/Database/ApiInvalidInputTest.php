<?php

use App\Support\Crypto\VaultCipher;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;

/*
| Every write of the citizen API refuses invalid input (ASVS V2.2; issue
| #828). The first test lists the API's writes from the router: a new
| write fails it until it is named here, with an invalid body or as one
| that takes no input. Each named write is then sent an empty body and a
| body of the wrong type or size, and must answer 422 for that field,
| without running the action. Answered as the citizen database role, with
| a filed case's proof or a signed-in account where the write needs one.
| Synthetic data only.
*/

const AII_PHONE = '+251911000828';

/**
 * The writes that take input: method, path, who may send it, a body of
 * the wrong type or size, and the field the refusal names.
 */
const AII_INVALID = [
    'api.v1.cases.file' => ['POST', '/api/v1/cases', 'anyone', ['description' => ['not text'], 'description_language' => 'en', 'pin' => '492107'], 'description'],
    'api.v1.receipts.open' => ['POST', '/api/v1/receipts/open', 'anyone', ['receipt' => 1234567890123456789, 'pin' => '492107'], 'receipt'],
    'api.v1.receipts.sheet' => ['POST', '/api/v1/receipts/sheet', 'anyone', ['receipt' => 'too-short'], 'receipt'],
    'api.v1.sign-in.phone' => ['POST', '/api/v1/sign-in/phone', 'anyone', ['phone' => ['+251911000828']], 'phone'],
    'api.v1.sign-in.phone.verify' => ['POST', '/api/v1/sign-in/phone/verify', 'anyone', ['challenge_id' => 'not-a-uuid', 'code' => '123456'], 'challenge_id'],
    'api.v1.sign-in.fayda' => ['POST', '/api/v1/sign-in/fayda', 'anyone', ['use_verified_name' => 'perhaps'], 'use_verified_name'],
    'api.v1.sign-in.fayda.verify' => ['POST', '/api/v1/sign-in/fayda/verify', 'anyone', ['flow' => 'flow', 'code' => 'code', 'state' => ['not text']], 'state'],
    'api.v1.account.cases.identity' => ['POST', '/api/v1/account/cases/{case}/identity', 'account', ['proof' => ['not text']], 'proof'],
    'api.v1.account.name.set' => ['PUT', '/api/v1/account/name', 'account', ['name' => ['not text']], 'name'],
    'api.v1.account.register' => ['POST', '/api/v1/account', 'anyone', ['name' => ['not text'], 'phone' => '+251911000829', 'password' => 'four synthetic test words'], 'name'],
    'api.v1.sign-in.password' => ['POST', '/api/v1/sign-in/password', 'anyone', ['login' => ['+251911000828'], 'password' => 'four synthetic test words'], 'login'],
    'api.v1.password-reset.start' => ['POST', '/api/v1/password-reset', 'anyone', ['login' => ['+251911000828']], 'login'],
    'api.v1.password-reset.finish' => ['POST', '/api/v1/password-reset/finish', 'anyone', ['reset_id' => 'not-a-uuid', 'code' => '123456', 'password' => 'four synthetic test words'], 'reset_id'],
    'api.v1.account.email.set' => ['PUT', '/api/v1/account/email', 'account', ['email' => ['not text']], 'email'],
    'api.v1.account.email.confirm' => ['POST', '/api/v1/account/email/confirm', 'account', ['confirmation_id' => 'not-a-uuid', 'code' => '123456'], 'confirmation_id'],
    'api.v1.account.password.set' => ['PUT', '/api/v1/account/password', 'account', ['password' => ['not text']], 'password'],
    'api.v1.cases.rate' => ['POST', '/api/v1/cases/{case}/rating', 'proof', ['score' => 9], 'score'],
    'api.v1.cases.appeal' => ['POST', '/api/v1/cases/{case}/appeal', 'proof', ['grounds_code' => 'not_a_ground'], 'grounds_code'],
    'api.v1.cases.evidence' => ['POST', '/api/v1/cases/{case}/evidence', 'proof', ['file' => 'not a file'], 'file'],
    'api.v1.cases.messages.post' => ['POST', '/api/v1/cases/{case}/messages', 'proof', ['body' => 'TOO-LONG'], 'body'],
    'api.v1.cases.answer' => ['POST', '/api/v1/cases/{case}/answer', 'proof', ['body' => ['not text']], 'body'],
    'api.v1.cases.notices.set' => ['PUT', '/api/v1/cases/{case}/notices', 'proof', ['channels' => 'sms'], 'channels'],
    'api.v1.cases.data-rights.request' => ['POST', '/api/v1/cases/{case}/data-rights', 'proof', ['rights' => ['not_a_right'], 'summary' => 'Synthetic summary of what I ask for.'], 'rights.0'],
    'api.v1.cases.retaliation-checkins.answer' => ['POST', '/api/v1/cases/{case}/retaliation-checkins/30', 'proof', ['answer' => 'maybe'], 'answer'],
    'api.v1.cases.receipt-copy' => ['POST', '/api/v1/cases/{case}/receipt-copy', 'proof', ['receipt' => 'HR-SYNTHETIC-RECEIPT', 'channel' => 'fax', 'contact' => 'x'], 'channel'],
    'api.v1.cases.confidential' => ['POST', '/api/v1/cases/{case}/confidential', 'proof', ['name' => ['not text']], 'name'],
];

/** The writes that take no input: the path, the proof or the session is all they read. */
const AII_NO_INPUT = [
    'api.v1.account.email.code',
    'api.v1.account.sign-ins.end',
    'api.v1.cases.retaliation-checkins.choose',
    'api.v1.cases.withdraw',
    'api.v1.sign-out',
];

/**
 * The writes that read a raw body in their caller's own shape, not JSON
 * fields: their own tests refuse a wrong one (the SMS aggregator's
 * webhook: 400, 401 and 413 in SmsInboundTest).
 */
const AII_RAW_BODY = [
    'api.v1.sms.inbound',
];

/** Signs the synthetic phone in on the API with a right code: the session token. */
function aiiSignIn(): string
{
    $challenge = test()->postJson('/api/v1/sign-in/phone?lang=en', ['phone' => AII_PHONE])->assertAccepted()->json('challenge_id');

    DB::statement('SET LOCAL ROLE NONE');
    $row = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);
    DB::statement('SET LOCAL ROLE gms_citizen');
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];

    return test()->postJson('/api/v1/sign-in/phone/verify?lang=en', ['challenge_id' => $challenge, 'code' => $code])->assertOk()->json('session');
}

/** How many rows the citizen's writes could have added, read as the owner. */
function aiiRows(): int
{
    DB::statement('SET LOCAL ROLE NONE');
    $count = (int) DB::scalar(
        'SELECT (SELECT count(*) FROM cases.cases) + (SELECT count(*) FROM audit.events) + (SELECT count(*) FROM identity.otp_challenges)',
    );
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $count;
}

beforeEach(function () {
    DB::beginTransaction();
    DB::statement('SET LOCAL ROLE gms_citizen');

    $filed = $this->postJson('/api/v1/cases', [
        'description' => 'Synthetic test complaint about a delayed permit.',
        'description_language' => 'en',
        'pin' => '492107',
    ])->assertCreated();
    $this->case = $filed->json('case_id');
    $this->proof = $filed->json('proof');
});

afterEach(function () {
    DB::rollBack();
});

it('names every write of the API here, with an invalid body or as taking no input', function () {
    $writes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => str_starts_with((string) $route->getName(), 'api.v1.')
            && array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) !== [])
        ->map(fn (Route $route): string => (string) $route->getName())
        ->sort()->values()->all();

    $named = [...array_keys(AII_INVALID), ...AII_NO_INPUT, ...AII_RAW_BODY];
    sort($named);

    expect($writes)->toBe($named);
});

it('refuses an empty body and a body of the wrong type or size, and runs nothing', function (string $name, string $variant) {
    [$method, $path, $who, $wrong, $field] = AII_INVALID[$name];
    $headers = match ($who) {
        'proof' => ['Authorization' => 'Bearer '.$this->proof],
        'account' => ['Authorization' => 'Bearer '.aiiSignIn()],
        default => [],
    };
    $body = $variant === 'empty' ? [] : array_map(fn (mixed $value): mixed => $value === 'TOO-LONG' ? str_repeat('a', 4001) : $value, $wrong);
    $before = aiiRows();

    $response = $this->json($method, str_replace('{case}', $this->case, $path).'?lang=en', $body, $headers);

    $response->assertUnprocessable()->assertJsonStructure(['message', 'errors']);
    if ($variant === 'wrong') {
        $response->assertJsonValidationErrorFor($field);
    }
    expect(aiiRows())->toBe($before);
})->with(array_keys(AII_INVALID))->with(['empty', 'wrong']);
