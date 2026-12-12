<?php

use App\Actions\Citizen\AddIdentity;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Identity\NotSignedIn;
use App\Support\Crypto\VaultCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Adding your identity to an anonymous case, part a (issue #398; A23;
| Q158): one-way, open anonymous cases only, audited with no data.
| Synthetic numbers and text only.
*/

const AID_PHONE = '+251911000601';
const AID_OTHER = '+251711000602';
const AID_PIN = '492107';

/** Runs $callback as gms_citizen, rolled back at the end. */
function aidAsCitizen(Closure $callback): mixed
{
    return test()->asRole('gms_citizen', null, $callback);
}

/** Signs $phone in on the API with a right code: the session token. */
function aidSignIn(string $phone): string
{
    $challenge = test()->postJson('/api/v1/sign-in/phone?lang=en', ['phone' => $phone])->assertAccepted()->json('challenge_id');

    DB::statement('SET LOCAL ROLE NONE');
    $row = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);
    DB::statement('SET LOCAL ROLE gms_citizen');
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];

    return test()->postJson('/api/v1/sign-in/phone/verify?lang=en', ['challenge_id' => $challenge, 'code' => $code])->assertOk()->json('session');
}

/** Files an anonymous case: its id, receipt and receipt proof. */
function aidFile(): TestResponse
{
    return test()->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic: the water office has not answered for two months.',
        'description_language' => 'en',
        'pin' => AID_PIN,
    ])->assertCreated();
}

function aidAdd(?string $token, string $caseId, string $proof): TestResponse
{
    $request = $token === null ? test() : test()->withToken($token);

    return $request->postJson("/api/v1/account/cases/{$caseId}/identity?lang=en", ['proof' => $proof]);
}

/** Runs SQL as the owner, inside the citizen's test transaction. */
function aidAsOwner(Closure $callback): mixed
{
    DB::statement('SET LOCAL ROLE NONE');
    $result = $callback();
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $result;
}

function aidCase(string $caseId): object
{
    return aidAsOwner(fn () => DB::selectOne('SELECT identity_mode, filer_ref, state, updated_at FROM cases.cases WHERE id = ?', [$caseId]));
}

function aidAccount(string $phoneToken): string
{
    return aidAsOwner(fn () => (string) DB::scalar(
        'SELECT account_id FROM identity.citizen_sign_ins WHERE token_hash = ?',
        [hash('sha256', $phoneToken)],
    ));
}

function aidEvents(string $caseId): array
{
    return aidAsOwner(fn () => DB::select(
        "SELECT actor_kind, actor_ref, actor_role, data::text AS data, subject FROM audit.events WHERE action = 'case.identity_added' AND case_id = ?",
        [$caseId],
    ));
}

/** Sets a case column as the owner, as a transition would. */
function aidSet(string $caseId, string $set, array $bindings = []): void
{
    aidAsOwner(function () use ($caseId, $set, $bindings) {
        DB::statement("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET {$set} WHERE id = ?", [...$bindings, $caseId]);
        DB::statement("SELECT set_config('app.in_transition', '', true)");
    });
}

it('adds the account to an anonymous case: identified, audited with no data, and listed in My grievances', function () {
    aidAsCitizen(function () {
        $token = aidSignIn(AID_PHONE);
        $account = aidAccount($token);
        $filed = aidFile();
        $caseId = $filed->json('case_id');
        $before = aidCase($caseId);

        $added = aidAdd($token, $caseId, $filed->json('proof'));

        $added->assertOk()
            ->assertJsonPath('case_id', $caseId)
            ->assertJsonPath('identity_mode', 'identified');
        $case = aidCase($caseId);
        $events = aidEvents($caseId);
        expect($added->json('proof'))->toStartWith('a.')
            ->and($added->headers->get('Cache-Control'))->toContain('no-store')
            ->and(strtotime($added->json('proof_expires_at')) - time())->toBeGreaterThan(14 * 60)->toBeLessThanOrEqual(15 * 60)
            ->and($case->identity_mode)->toBe('identified')
            ->and($case->filer_ref)->toBe($account)
            ->and($case->state)->toBe($before->state)
            ->and($case->updated_at)->not->toBe($before->updated_at)
            ->and($events)->toHaveCount(1)
            ->and($events[0]->actor_kind)->toBe('citizen')
            ->and($events[0]->actor_ref)->toBeNull()
            ->and($events[0]->actor_role)->toBeNull()
            ->and($events[0]->data)->toBe('{}')
            ->and($events[0]->subject)->toBe("cases.cases:{$caseId}");

        $this->withToken($added->json('proof'))->getJson("/api/v1/cases/{$caseId}")->assertOk()
            ->assertJsonPath('reference', $filed->json('reference'));
        $this->withToken($token)->getJson('/api/v1/account/cases?lang=en')->assertOk()
            ->assertJsonPath('cases.0.case_id', $caseId);
        $this->postJson('/api/v1/receipts/open', ['receipt' => $filed->json('receipt'), 'pin' => AID_PIN])
            ->assertOk()->assertJsonPath('cases.0.case_id', $caseId);
    });
});

it('returns the action\'s proof and expiry', function () {
    aidAsCitizen(function () {
        $token = aidSignIn(AID_PHONE);
        $filed = aidFile();

        $added = app(AddIdentity::class)->add($token, $filed->json('case_id'), $filed->json('proof'));

        expect($added['proof'])->toStartWith('a.')
            ->and($added['expires_at']->getTimestamp() - time())->toBeGreaterThan(14 * 60)->toBeLessThanOrEqual(15 * 60)
            ->and(aidAsOwner(fn () => DB::scalar('SELECT identity.check_proof(?, ?::uuid)', [$added['proof'], $filed->json('case_id')])))->not->toBeNull();
    });
});

it('adds nothing without a live sign-in', function () {
    aidAsCitizen(function () {
        $token = aidSignIn(AID_PHONE);
        $filed = aidFile();
        $caseId = $filed->json('case_id');
        $proof = $filed->json('proof');

        aidAdd(null, $caseId, $proof)->assertUnauthorized()->assertJsonPath('message', __('api.account.signed_out', [], 'en'));
        aidAdd('not-a-token', $caseId, $proof)->assertUnauthorized();
        aidAdd(str_repeat('ab', 32), $caseId, $proof)->assertUnauthorized();
        $this->withToken($token)->postJson('/api/v1/sign-out')->assertNoContent();
        aidAdd($token, $caseId, $proof)->assertUnauthorized();

        expect(fn () => app(AddIdentity::class)->add($token, $caseId, $proof))->toThrow(NotSignedIn::class)
            ->and(fn () => app(AddIdentity::class)->add(null, $caseId, $proof))->toThrow(NotSignedIn::class)
            ->and(aidCase($caseId)->identity_mode)->toBe('anonymous')
            ->and(aidCase($caseId)->filer_ref)->toBeNull()
            ->and(aidEvents($caseId))->toBe([]);
    });
});

it('adds nothing with a wrong proof, or another case\'s proof', function () {
    aidAsCitizen(function () {
        $token = aidSignIn(AID_PHONE);
        $mine = aidFile();
        $theirs = aidFile();
        $caseId = $mine->json('case_id');

        aidAdd($token, $caseId, 'r.wrong')->assertNotFound()->assertJsonPath('message', __('api.case.not_found', [], 'en'));
        aidAdd($token, $caseId, $theirs->json('proof'))->assertNotFound();
        aidAdd($token, '0190c0de-0000-7000-8000-000000000000', $mine->json('proof'))->assertNotFound();

        expect(fn () => app(AddIdentity::class)->add($token, $caseId, 'r.wrong'))->toThrow(CaseNotFound::class)
            ->and(aidCase($caseId)->identity_mode)->toBe('anonymous')
            ->and(aidEvents($caseId))->toBe([]);
    });
});

it('refuses a case that is already identified, without changing its filer', function () {
    aidAsCitizen(function () {
        $mine = aidSignIn(AID_PHONE);
        $other = aidSignIn(AID_OTHER);
        $filed = aidFile();
        $caseId = $filed->json('case_id');
        aidAdd($mine, $caseId, $filed->json('proof'))->assertOk();

        aidAdd($other, $caseId, $filed->json('proof'))->assertConflict()->assertJsonPath('message', __('api.case.not_now', [], 'en'));
        aidAdd($mine, $caseId, $filed->json('proof'))->assertConflict();

        expect(fn () => app(AddIdentity::class)->add($other, $caseId, $filed->json('proof')))->toThrow(TransitionNotAllowed::class)
            ->and(aidCase($caseId)->filer_ref)->toBe(aidAccount($mine))
            ->and(aidEvents($caseId))->toHaveCount(1);
    });
});

it('refuses a confidential case and a case with no identity mode', function () {
    aidAsCitizen(function () {
        $token = aidSignIn(AID_PHONE);
        $confidential = aidFile();
        $unset = aidFile();
        aidSet($confidential->json('case_id'), "identity_mode = 'confidential'");
        aidAsOwner(fn () => DB::update('ALTER TABLE cases.cases DISABLE TRIGGER guard_identity'));
        aidSet($unset->json('case_id'), 'identity_mode = NULL');
        aidAsOwner(fn () => DB::update('ALTER TABLE cases.cases ENABLE TRIGGER guard_identity'));

        aidAdd($token, $confidential->json('case_id'), $confidential->json('proof'))->assertConflict();
        aidAdd($token, $unset->json('case_id'), $unset->json('proof'))->assertConflict();

        expect(aidCase($confidential->json('case_id'))->filer_ref)->toBeNull()
            ->and(aidCase($unset->json('case_id'))->identity_mode)->toBeNull();
    });
});

it('refuses a closed case, but takes one in any open state', function () {
    aidAsCitizen(function () {
        $token = aidSignIn(AID_PHONE);
        $closed = aidFile();
        $resolved = aidFile();
        aidSet($closed->json('case_id'), "state = 'closed', closure_reason = 'withdrawn', closed_at = now()");
        aidSet($resolved->json('case_id'), "state = 'resolved'");

        aidAdd($token, $closed->json('case_id'), $closed->json('proof'))->assertConflict();
        aidAdd($token, $resolved->json('case_id'), $resolved->json('proof'))->assertOk();

        expect(aidCase($closed->json('case_id'))->identity_mode)->toBe('anonymous')
            ->and(aidCase($resolved->json('case_id'))->identity_mode)->toBe('identified');
    });
});

it('treats a tombstoned case as not found', function () {
    aidAsCitizen(function () {
        $token = aidSignIn(AID_PHONE);
        $filed = aidFile();
        $caseId = $filed->json('case_id');
        aidAsOwner(fn () => DB::update("UPDATE cases.cases SET description = NULL, description_language = NULL, incident_date = NULL, woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$caseId]));

        expect(fn () => DB::transaction(fn () => DB::select(
            'SELECT * FROM citizen.add_identity(?, ?::uuid, ?)',
            [hash('sha256', $token), $caseId, $filed->json('proof')],
        )))->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('P0002'));
        expect(aidCase($caseId)->identity_mode)->toBe('anonymous');
    });
});

it('refuses a proof field that is missing, not a string or too long', function () {
    aidAsCitizen(function () {
        $token = aidSignIn(AID_PHONE);
        $filed = aidFile();
        $caseId = $filed->json('case_id');

        $this->withToken($token)->postJson("/api/v1/account/cases/{$caseId}/identity?lang=en", [])
            ->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->withToken($token)->postJson("/api/v1/account/cases/{$caseId}/identity?lang=en", ['proof' => ['r.x']])
            ->assertUnprocessable()->assertJsonValidationErrors('proof');
        aidAdd($token, $caseId, str_repeat('x', 513))->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->withToken($token)->postJson('/api/v1/account/cases/not-a-uuid/identity?lang=en', ['proof' => 'r.x'])->assertNotFound();

        expect(aidCase($caseId)->identity_mode)->toBe('anonymous');
    });
});

it('never takes an identity mode back, but lets an unset mode be set', function (string $from, ?string $to, bool $allowed) {
    $case = $this->case('AID-MODE', null);
    DB::statement("SELECT set_config('app.in_transition', 'on', true)");
    if ($from !== 'unset') {
        DB::update('UPDATE cases.cases SET identity_mode = ? WHERE id = ?', [$from, $case]);
    }

    $move = fn () => DB::transaction(fn () => DB::update('UPDATE cases.cases SET identity_mode = ? WHERE id = ?', [$to, $case]));

    if ($allowed) {
        $move();
        expect(DB::scalar('SELECT identity_mode FROM cases.cases WHERE id = ?', [$case]))->toBe($to);
    } else {
        expect($move)->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('55000'));
    }
})->with([
    'unset to anonymous' => ['unset', 'anonymous', true],
    'unset to identified' => ['unset', 'identified', true],
    'anonymous to confidential' => ['anonymous', 'confidential', true],
    'anonymous to identified' => ['anonymous', 'identified', true],
    'anonymous to unset' => ['anonymous', null, false],
    'identified to anonymous' => ['identified', 'anonymous', false],
    'identified to confidential' => ['identified', 'confidential', false],
    'identified to unset' => ['identified', null, false],
    'confidential to anonymous' => ['confidential', 'anonymous', false],
    'confidential to identified' => ['confidential', 'identified', true],
    'confidential to unset' => ['confidential', null, false],
]);

it('never changes or clears a filer, except when the case is tombstoned', function () {
    $first = (string) DB::scalar('SELECT gen_random_uuid()');
    $second = (string) DB::scalar('SELECT gen_random_uuid()');
    $case = $this->case('AID-FILER', null);
    $set = fn (?string $filer, string $extra = '') => DB::transaction(fn () => DB::update("UPDATE cases.cases SET filer_ref = ?{$extra} WHERE id = ?", [$filer, $case]));
    $code = function (Closure $move): ?string {
        try {
            $move();
        } catch (QueryException $e) {
            return $e->getCode();
        }

        return null;
    };

    expect($code(fn () => $set($first)))->toBeNull()
        ->and($code(fn () => $set($second)))->toBe('55000')
        ->and($code(fn () => $set(null)))->toBe('55000')
        ->and($code(fn () => $set($first, ', description = description')))->toBeNull()
        ->and($code(fn () => $set($second, ', tombstoned_at = now()')))->toBe('55000')
        ->and($code(fn () => $set(null, ', tombstoned_at = now()')))->toBeNull()
        ->and(DB::scalar('SELECT filer_ref FROM cases.cases WHERE id = ?', [$case]))->toBeNull();
});

it('lets only the citizen role call add_identity, and no one call the guard', function () {
    $call = fn () => DB::select("SELECT * FROM citizen.add_identity(repeat('a', 64), gen_random_uuid(), 'r.x')");

    expect($this->asRole('gms_staff', null, fn () => $this->isDenied($call)))->toBeTrue()
        ->and($this->asRole('gms_worker', null, fn () => $this->isDenied($call)))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'citizen.add_identity(text, uuid, text)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'cases.guard_identity()', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('gms_citizen', 'citizen.add_identity(text, uuid, text)', 'EXECUTE')"))->toBeTrue()
        ->and(DB::scalar("SELECT prosecdef FROM pg_proc WHERE oid = 'citizen.add_identity(text, uuid, text)'::regprocedure"))->toBeTrue();
});
