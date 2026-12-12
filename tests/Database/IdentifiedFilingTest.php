<?php

use App\Actions\Citizen\AccountSessions;
use App\Actions\Citizen\MyCases;
use App\Actions\Citizen\PhoneSignIn;
use App\Actions\Intake\OpenReceipt;
use App\Actions\Intake\RegisterCase;
use App\Domain\Identity\AccountSession;
use App\Domain\Identity\MyCase;
use App\Domain\Identity\NotSignedIn;
use App\Domain\Intake\ReceiptOutcome;
use App\Domain\Intake\RegisteredCase;
use App\Domain\Intake\Submission;
use App\Support\Crypto\VaultCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Identified filing and My grievances, part d (issue #378; A25; Q148). The
| citizen site acts as gms_citizen; the owner only sets up and reads what a
| test checks. Synthetic numbers and text only.
*/

const IDF_PHONE = '+251911000401';
const IDF_OTHER = '+251711000402';

/** Runs $callback as gms_citizen, keeping what it did in the test's transaction, or nothing when it throws. */
function idfAsCitizen(Closure $callback): mixed
{
    DB::statement('SAVEPOINT idf_citizen');
    DB::statement('SET LOCAL ROLE gms_citizen');
    try {
        $result = $callback();
    } catch (Throwable $e) {
        DB::statement('ROLLBACK TO SAVEPOINT idf_citizen');
        DB::statement('RESET ROLE');

        throw $e;
    }
    DB::statement('RESET ROLE');
    DB::statement('RELEASE SAVEPOINT idf_citizen');

    return $result;
}

/** Signs $phone in with a right code. Earlier codes move an hour back, so the hourly limit allows it. */
function idfSignIn(string $phone): AccountSession
{
    DB::statement('ALTER TABLE identity.otp_challenges DISABLE TRIGGER guard_otp_challenge');
    DB::update("UPDATE identity.otp_challenges SET requested_at = requested_at - interval '61 minutes'");
    DB::statement('ALTER TABLE identity.otp_challenges ENABLE TRIGGER guard_otp_challenge');
    DB::update("UPDATE identity.citizen_accounts SET last_sign_in_at = last_sign_in_at - interval '61 minutes'");

    $challenge = idfAsCitizen(fn () => app(PhoneSignIn::class)->start($phone, 'en'));
    $row = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];
    $session = idfAsCitizen(fn () => app(PhoneSignIn::class)->verify($challenge, $code));
    expect($session)->toBeInstanceOf(AccountSession::class);

    return $session;
}

function idfSubmission(string $description = 'Synthetic: the road office has not answered for two months.', string $channel = 'web'): Submission
{
    return new Submission(channel: $channel, locale: 'en', description: $description, descriptionLanguage: 'en');
}

function idfFile(?string $token, ?Submission $submission = null): RegisteredCase
{
    return idfAsCitizen(fn () => app(RegisterCase::class)->handleIdentified($submission ?? idfSubmission(), '492107', $token));
}

/** citizen.case_view as gms_citizen: the case, or null when the proof does not open it. */
function idfView(string $caseId, string $proof): ?object
{
    DB::statement('SAVEPOINT idf_view');
    try {
        DB::statement('SET LOCAL ROLE gms_citizen');
        $row = DB::selectOne('SELECT * FROM citizen.case_view(?::uuid, ?)', [$caseId, $proof]);
        DB::statement('RESET ROLE');
        DB::statement('RELEASE SAVEPOINT idf_view');

        return $row;
    } catch (QueryException $e) {
        DB::statement('ROLLBACK TO SAVEPOINT idf_view');
        DB::statement('RESET ROLE');
        expect($e->getCode())->toBe('P0002');

        return null;
    }
}

/** The SQLSTATE of $sql run as $role, or '' when it ran. */
function idfState(string $role, string $sql, array $bindings = []): string
{
    DB::statement('SAVEPOINT idf_state');
    try {
        DB::statement("SET LOCAL ROLE {$role}");
        DB::select($sql, $bindings);
        DB::statement('ROLLBACK TO SAVEPOINT idf_state');
        DB::statement('RESET ROLE');

        return '';
    } catch (QueryException $e) {
        DB::statement('ROLLBACK TO SAVEPOINT idf_state');
        DB::statement('RESET ROLE');

        return (string) $e->getCode();
    }
}

function idfPayload(array $overrides = []): string
{
    return (string) json_encode(array_merge([
        'identity_mode' => 'identified', 'channel' => 'web', 'locale' => 'en',
        'description' => 'Synthetic.', 'description_language' => 'en',
    ], $overrides));
}

/** A proof as identity.make_account_proof makes it, as the owner. */
function idfAccountProof(string $accountId, string $caseId, string $expires = "now() + interval '15 minutes'"): string
{
    return (string) DB::scalar("SELECT identity.make_account_proof(?::uuid, ?::uuid, {$expires})", [$accountId, $caseId]);
}

/** A genuinely signed proof of another kind than "r" or "a", as the owner. */
function idfOtherKindProof(string $accountId, string $caseId): string
{
    return (string) DB::scalar(
        "SELECT format('x.%s.%s.%s.%s.%s', s.id, ?::uuid, ?::uuid, e.at,
           encode(identity.hmac_sha256(s.secret, convert_to(format('x|%s|%s|%s', ?::uuid, ?::uuid, e.at), 'UTF8')), 'hex'))
         FROM identity.proof_secrets s, (SELECT extract(epoch FROM now() + interval '15 minutes')::bigint AS at) e
         ORDER BY s.id DESC LIMIT 1",
        [$accountId, $caseId, $accountId, $caseId],
    );
}

function idfForce(string $caseId, array $columns): void
{
    // A state the guard on identity changes (#398) forbids: forced here, to
    // show the proof check still refuses it.
    DB::statement('ALTER TABLE cases.cases DISABLE TRIGGER guard_identity');
    DB::select("SELECT set_config('app.in_transition', 'on', true)");
    $sets = implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($columns)));
    DB::update("UPDATE cases.cases SET {$sets} WHERE id = ?", [...array_values($columns), $caseId]);
    DB::select("SELECT set_config('app.in_transition', 'off', true)");
    DB::statement('ALTER TABLE cases.cases ENABLE TRIGGER guard_identity');
}

it('files an identified case for the signed-in account, with an account proof and a receipt', function () {
    $session = idfSignIn(IDF_PHONE);
    $registered = idfFile($session->token);
    $case = DB::selectOne('SELECT * FROM cases.cases WHERE id = ?', [$registered->caseId]);
    $opened = app(OpenReceipt::class)->handle($registered->receipt->display(), '492107');

    expect($case->identity_mode)->toBe('identified')
        ->and($case->filer_ref)->toBe($session->accountId)
        ->and($case->channel)->toBe('web')
        ->and($case->state)->toBe('registered')
        ->and($registered->proof)->toStartWith('a.')
        ->and($registered->proofExpiresAt->getTimestamp() - time())->toBeGreaterThan(14 * 60)->toBeLessThanOrEqual(15 * 60)
        ->and(idfView($registered->caseId, $registered->proof)?->reference)->toBe($registered->reference)
        ->and($opened->outcome)->toBe(ReceiptOutcome::Opened)
        ->and(array_keys($opened->proofs))->toBe([$registered->caseId])
        ->and(DB::scalar('SELECT count(*) FROM identity.vault_entries WHERE case_id = ?', [$registered->caseId]))->toBe(0)
        ->and(DB::scalar(
            "SELECT count(*) FROM audit.events WHERE action = 'case.state_changed' AND case_id = ?
               AND actor_kind = 'citizen' AND actor_ref IS NULL AND data->>'identity_mode' = 'identified'",
            [$registered->caseId],
        ))->toBe(1);
});

it('files on the app channel too, and on no other', function () {
    $session = idfSignIn(IDF_PHONE);

    expect(DB::scalar('SELECT channel FROM cases.cases WHERE id = ?', [idfFile($session->token, idfSubmission(channel: 'app'))->caseId]))->toBe('app')
        ->and(fn () => idfFile($session->token, idfSubmission(channel: 'sms')))->toThrow(QueryException::class, '22023');
});

it('files nothing without a live sign-in', function (Closure $token) {
    $session = idfSignIn(IDF_PHONE);
    $given = $token($session);

    expect(fn () => idfFile($given))->toThrow(NotSignedIn::class)
        ->and(DB::scalar('SELECT count(*) FROM cases.cases'))->toBe(0);
})->with([
    'no token' => [fn (AccountSession $s): ?string => null],
    'not a token' => [fn (AccountSession $s): ?string => 'not-a-token'],
    'an unknown token' => [fn (AccountSession $s): ?string => AccountSessions::newToken()],
    'a signed-out token' => [function (AccountSession $s): ?string {
        idfAsCitizen(fn () => app(AccountSessions::class)->signOut($s->token));

        return $s->token;
    }],
]);

it('checks the PIN before the session', function () {
    expect(fn () => idfAsCitizen(fn () => app(RegisterCase::class)->handleIdentified(idfSubmission(), '123456', null)))
        ->toThrow(InvalidArgumentException::class);
});

it('opens a case with an account proof only while the case is the account\'s own', function () {
    $mine = idfSignIn(IDF_PHONE);
    $other = idfSignIn(IDF_OTHER);
    $registered = idfFile($mine->token);
    $case = $registered->caseId;
    $parts = explode('.', $registered->proof);
    $tampered = implode('.', [...array_slice($parts, 0, 5), str_repeat('0', 64)]);
    $asReceipt = 'r'.substr($registered->proof, 1);

    expect(idfView($case, idfAccountProof($other->accountId, $case)))->toBeNull()
        ->and(idfView($case, $tampered))->toBeNull()
        ->and(idfView($case, $asReceipt))->toBeNull()
        ->and(idfView($case, idfOtherKindProof($mine->accountId, $case)))->toBeNull()
        ->and(idfView($case, idfAccountProof($mine->accountId, $case, "now() - interval '1 second'")))->toBeNull()
        ->and(idfView($case, idfAccountProof($mine->accountId, $case))?->reference)->toBe($registered->reference);

    idfForce($case, ['filer_ref' => $other->accountId]);
    expect(idfView($case, $registered->proof))->toBeNull();

    idfForce($case, ['filer_ref' => $mine->accountId, 'identity_mode' => 'confidential']);
    expect(idfView($case, $registered->proof))->toBeNull();
});

it('gives an account proof for no case it was not made for', function () {
    $session = idfSignIn(IDF_PHONE);
    $first = idfFile($session->token);
    $second = idfFile($session->token, idfSubmission('Synthetic: a second complaint about the same office.'));

    expect(idfView($second->caseId, $first->proof))->toBeNull()
        ->and(idfView($second->caseId, $second->proof)?->reference)->toBe($second->reference);
});

it('asks no receipt copy with an account proof', function () {
    $session = idfSignIn(IDF_PHONE);
    $registered = idfFile($session->token);

    expect(idfState('gms_citizen', 'SELECT citizen.request_receipt_copy(?::uuid, ?, ?, ?, ?, ?, ?)', [
        $registered->caseId, $registered->proof, 'local:v1:'.str_repeat('a', 64), 'sms', 'k', 'v1.a.b.c', 'v1.a.b.c',
    ]))->toBe('55000');
});

it('lists the account\'s own identified cases, newest first, each with a proof that opens it', function () {
    $mine = idfSignIn(IDF_PHONE);
    $other = idfSignIn(IDF_OTHER);
    $first = idfFile($mine->token);
    $second = idfFile($mine->token, idfSubmission('Synthetic: a second complaint about the same office.'));
    idfFile($other->token);
    DB::update("UPDATE cases.cases SET created_at = created_at - interval '1 day' WHERE id = ?", [$first->caseId]);

    $list = idfAsCitizen(fn () => app(MyCases::class)->list($mine->token));

    expect($list)->toHaveCount(2)
        ->and(array_map(fn (MyCase $c): string => $c->caseId, $list))->toBe([$second->caseId, $first->caseId])
        ->and($list[0]->reference)->toBe($second->reference)
        ->and($list[0]->publicStage)->toBe((string) DB::scalar('SELECT cases.public_stage(state) FROM cases.cases WHERE id = ?', [$second->caseId]))
        ->and($list[1]->filedAt->format(DATE_RFC3339))->toBe((new DateTimeImmutable((string) DB::scalar('SELECT created_at FROM cases.cases WHERE id = ?', [$first->caseId])))->format(DATE_RFC3339))
        ->and($list[0]->proofExpiresAt->getTimestamp() - time())->toBeGreaterThan(14 * 60)->toBeLessThanOrEqual(15 * 60)
        ->and(idfView($first->caseId, $list[1]->proof)?->reference)->toBe($first->reference)
        ->and(idfView($second->caseId, $list[0]->proof)?->reference)->toBe($second->reference);
});

it('lists nothing without a live sign-in', function () {
    $session = idfSignIn(IDF_PHONE);
    idfFile($session->token);
    idfAsCitizen(fn () => app(AccountSessions::class)->signOut($session->token));

    expect(idfAsCitizen(fn () => app(MyCases::class)->list($session->token)))->toBe([])
        ->and(idfAsCitizen(fn () => app(MyCases::class)->list(null)))->toBe([])
        ->and(idfAsCitizen(fn () => app(MyCases::class)->list('not-a-token')))->toBe([])
        ->and(idfAsCitizen(fn () => DB::select('SELECT * FROM citizen.account_cases(?)', [hash('sha256', AccountSessions::newToken())])))->toBe([]);
});

it('refuses what a signed-in filing may not hold', function (array $overrides, string $state) {
    $session = idfSignIn(IDF_PHONE);

    expect(idfState('gms_citizen', 'SELECT * FROM citizen.register_identified_case(?, ?::jsonb, ?, ?)', [
        hash('sha256', $session->token), idfPayload($overrides), 'local:v1:'.str_repeat('b', 64), '$argon2id$x',
    ]))->toBe($state);
})->with([
    'anonymous' => [['identity_mode' => 'anonymous'], '22023'],
    'confidential' => [['identity_mode' => 'confidential'], '22023'],
    'no mode' => [['identity_mode' => null], '22023'],
    'assisted channel' => [['channel' => 'assisted'], '22023'],
    'telegram channel' => [['channel' => 'telegram'], '22023'],
    'map point' => [['map_point' => '(9.31,42.12)'], '0A000'],
    'no description' => [['description' => ''], '22023'],
]);

it('takes an identified filing only for an existing account', function (?string $vault) {
    expect(idfState('gms_owner', "SELECT * FROM intake.create_case(?::jsonb, ?, ?, ?::jsonb, ARRAY['web'], 'citizen', NULL, NULL, NULL)", [
        idfPayload(), 'local:v1:'.str_repeat('c', 64), '$argon2id$x', $vault,
    ]))->toBe('22023');
})->with([
    'no account' => [null],
    'not an object' => ['"x"'],
    'an unknown account' => ['{"account_id": "00000000-0000-7000-8000-000000000999"}'],
    'not a uuid' => ['{"account_id": "nobody"}'],
]);

it('lets the citizen site call the new functions and nothing else', function () {
    $session = idfSignIn(IDF_PHONE);
    $hash = hash('sha256', $session->token);

    expect(idfState('gms_citizen', 'SELECT * FROM citizen.account_cases(?)', [$hash]))->toBe('')
        ->and(idfState('gms_citizen', 'SELECT identity.make_account_proof(?::uuid, gen_random_uuid(), now())', [$session->accountId]))->toBe('42501')
        ->and(idfState('gms_staff', 'SELECT * FROM citizen.account_cases(?)', [$hash]))->toBe('42501')
        ->and(idfState('gms_staff', 'SELECT * FROM citizen.register_identified_case(?, ?::jsonb, ?, ?)', [$hash, idfPayload(), 'x', 'y']))->toBe('42501')
        ->and(idfState('gms_worker', 'SELECT * FROM citizen.account_cases(?)', [$hash]))->toBe('42501')
        ->and(DB::scalar("SELECT has_function_privilege('public', 'identity.make_account_proof(uuid, uuid, timestamptz)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'citizen.register_identified_case(text, jsonb, text, text)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'citizen.account_cases(text)', 'EXECUTE')"))->toBeFalse();
});
