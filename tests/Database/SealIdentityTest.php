<?php

use App\Actions\Citizen\SealCaseIdentity;
use App\Domain\Cases\CaseNotFound;
use App\Domain\Cases\TransitionNotAllowed;
use App\Domain\Intake\ConfidentialIdentity;
use App\Support\Crypto\VaultCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Adding your identity to an anonymous case, part b: confidential (issue
| #400; A23; Q159). Synthetic names, numbers and text only.
*/

const SID_PIN = '492107';
const SID_SEALED = 'v1.aaaa.bbbb.cccc';

/** Runs $callback as gms_citizen, rolled back at the end. */
function sidAsCitizen(Closure $callback): mixed
{
    return test()->asRole('gms_citizen', null, $callback);
}

/** Runs SQL as the owner, inside the citizen's test transaction. */
function sidAsOwner(Closure $callback): mixed
{
    DB::statement('SET LOCAL ROLE NONE');
    $result = $callback();
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $result;
}

/** Files an anonymous case on the API: its id, receipt and proof. */
function sidFile(): TestResponse
{
    return test()->postJson('/api/v1/cases?lang=en', [
        'description' => 'Synthetic: the land office has not answered for two months.',
        'description_language' => 'en',
        'pin' => SID_PIN,
    ])->assertCreated();
}

function sidSeal(?string $proof, string $caseId, array $body): TestResponse
{
    $request = $proof === null ? test() : test()->withToken($proof);

    return $request->postJson("/api/v1/cases/{$caseId}/confidential?lang=en", $body);
}

function sidCase(string $caseId): object
{
    return sidAsOwner(fn () => DB::selectOne('SELECT identity_mode, filer_ref, state, updated_at FROM cases.cases WHERE id = ?', [$caseId]));
}

function sidVault(string $caseId): ?object
{
    return sidAsOwner(fn () => DB::selectOne('SELECT * FROM identity.vault_entries WHERE case_id = ?', [$caseId]));
}

/** @return list<object> */
function sidContacts(string $caseId): array
{
    return sidAsOwner(fn () => DB::select('SELECT * FROM identity.vault_contacts WHERE case_id = ?', [$caseId]));
}

/** @return list<object> */
function sidEvents(string $caseId): array
{
    return sidAsOwner(fn () => DB::select(
        "SELECT actor_kind, actor_ref, actor_role, data::text AS data, subject FROM audit.events WHERE action = 'case.identity_sealed' AND case_id = ?",
        [$caseId],
    ));
}

/** Sets a case column as the owner, as a transition would. */
function sidSet(string $caseId, string $set): void
{
    sidAsOwner(function () use ($caseId, $set) {
        DB::statement("SELECT set_config('app.in_transition', 'on', true)");
        DB::update("UPDATE cases.cases SET {$set} WHERE id = ?", [$caseId]);
        DB::statement("SELECT set_config('app.in_transition', '', true)");
    });
}

/** Calls the database function directly, returning the error code or null. */
function sidCall(string $caseId, string $proof, mixed $vault): ?string
{
    try {
        DB::transaction(fn () => DB::select('SELECT citizen.seal_identity(?::uuid, ?, ?::jsonb)', [$caseId, $proof, json_encode($vault, JSON_THROW_ON_ERROR)]));
    } catch (QueryException $e) {
        return $e->getCode();
    }

    return null;
}

it('seals the name and contact of an anonymous case, which becomes confidential', function () {
    sidAsCitizen(function () {
        $filed = sidFile();
        $caseId = $filed->json('case_id');
        $before = sidCase($caseId);

        $sealed = sidSeal($filed->json('proof'), $caseId, ['name' => 'Synthetic Filer Name', 'contact_channel' => 'sms', 'contact' => '0911 22 33 44']);

        $sealed->assertNoContent();
        $case = sidCase($caseId);
        $vault = sidVault($caseId);
        $contacts = sidContacts($caseId);
        $events = sidEvents($caseId);
        $cipher = app(VaultCipher::class);
        expect($sealed->headers->get('Cache-Control'))->toContain('no-store')
            ->and($case->identity_mode)->toBe('confidential')
            ->and($case->filer_ref)->toBe($vault->id)
            ->and(substr($vault->id, 14, 1))->toBe('4')
            ->and($case->state)->toBe($before->state)
            ->and($case->updated_at)->not->toBe($before->updated_at)
            ->and($vault->key_id)->toBe('vault-kek')
            ->and($vault->represented_person_enc)->toBeNull()
            ->and($cipher->open($vault->wrapped_dek, ['name_enc' => $vault->name_enc], VaultCipher::VAULT_KEK, 'identity.vault_entries')['name_enc'])->toBe('Synthetic Filer Name')
            ->and($contacts)->toHaveCount(1)
            ->and($contacts[0]->channel)->toBe('sms')
            ->and($contacts[0]->key_id)->toBe('contact-kek')
            ->and($cipher->open($contacts[0]->wrapped_dek, ['contact_enc' => $contacts[0]->contact_enc], VaultCipher::CONTACT_KEK, 'identity.vault_contacts')['contact_enc'])->toBe('+251911223344')
            ->and($events)->toHaveCount(1)
            ->and($events[0]->actor_kind)->toBe('citizen')
            ->and($events[0]->actor_ref)->toBeNull()
            ->and($events[0]->actor_role)->toBeNull()
            ->and($events[0]->data)->toBe('{"contact": true}')
            ->and($events[0]->subject)->toBe("cases.cases:{$caseId}")
            ->and(sidAsOwner(fn () => DB::scalar("SELECT count(*) FROM cases.cases c WHERE c::text LIKE '%Synthetic Filer%' OR c::text LIKE '%911223344%'")))->toBe(0);

        $this->withToken($filed->json('proof'))->getJson("/api/v1/cases/{$caseId}")->assertOk();
        $this->postJson('/api/v1/receipts/open', ['receipt' => $filed->json('receipt'), 'pin' => SID_PIN])
            ->assertOk()->assertJsonPath('cases.0.case_id', $caseId);
    });
});

it('seals a name without a contact, and the action does the same', function () {
    sidAsCitizen(function () {
        $first = sidFile();
        $second = sidFile();

        sidSeal($first->json('proof'), $first->json('case_id'), ['name' => 'Synthetic Name'])->assertNoContent();
        app(SealCaseIdentity::class)->seal($second->json('case_id'), $second->json('proof'), new ConfidentialIdentity('Synthetic Other'));

        foreach ([$first, $second] as $filed) {
            expect(sidCase($filed->json('case_id'))->identity_mode)->toBe('confidential')
                ->and(sidContacts($filed->json('case_id')))->toBe([])
                ->and(sidEvents($filed->json('case_id'))[0]->data)->toBe('{"contact": false}');
        }
    });
});

it('seals an email contact on its own channel', function () {
    sidAsCitizen(function () {
        $filed = sidFile();
        $caseId = $filed->json('case_id');

        sidSeal($filed->json('proof'), $caseId, ['name' => 'Synthetic Name', 'contact_channel' => 'email', 'contact' => 'filer@example.invalid'])->assertNoContent();

        $contacts = sidContacts($caseId);
        expect($contacts)->toHaveCount(1)
            ->and($contacts[0]->channel)->toBe('email')
            ->and(app(VaultCipher::class)->open($contacts[0]->wrapped_dek, ['contact_enc' => $contacts[0]->contact_enc], VaultCipher::CONTACT_KEK, 'identity.vault_contacts')['contact_enc'])
            ->toBe('filer@example.invalid');
    });
});

it('refuses a case with no identity mode', function () {
    sidAsCitizen(function () {
        $filed = sidFile();
        $caseId = $filed->json('case_id');
        sidAsOwner(function () use ($caseId) {
            DB::statement('ALTER TABLE cases.cases DISABLE TRIGGER guard_identity');
            DB::update('UPDATE cases.cases SET identity_mode = NULL WHERE id = ?', [$caseId]);
            DB::statement('ALTER TABLE cases.cases ENABLE TRIGGER guard_identity');
        });

        sidSeal($filed->json('proof'), $caseId, ['name' => 'Synthetic Name'])->assertConflict();
        expect(sidCase($caseId)->identity_mode)->toBeNull()
            ->and(sidVault($caseId))->toBeNull();
    });
});

it('needs the represented person for a representative\'s case, and keeps it sealed', function () {
    sidAsCitizen(function () {
        $filed = sidFile();
        $caseId = $filed->json('case_id');
        sidAsOwner(fn () => DB::update("UPDATE cases.cases SET filed_by = 'representative' WHERE id = ?", [$caseId]));

        sidSeal($filed->json('proof'), $caseId, ['name' => 'Synthetic Representative'])
            ->assertUnprocessable()->assertJsonPath('message', __('api.case.invalid', [], 'en'));
        expect(sidCase($caseId)->identity_mode)->toBe('anonymous')
            ->and(fn () => app(SealCaseIdentity::class)->seal($caseId, $filed->json('proof'), new ConfidentialIdentity('Synthetic Representative')))
            ->toThrow(InvalidArgumentException::class);

        sidSeal($filed->json('proof'), $caseId, ['name' => 'Synthetic Representative', 'represented_person' => 'Synthetic Person'])->assertNoContent();
        $vault = sidVault($caseId);
        expect(app(VaultCipher::class)->open($vault->wrapped_dek, ['represented_person_enc' => $vault->represented_person_enc], VaultCipher::VAULT_KEK, 'identity.vault_entries')['represented_person_enc'])
            ->toBe('Synthetic Person');
    });
});

it('seals nothing without the right proof', function () {
    sidAsCitizen(function () {
        $mine = sidFile();
        $theirs = sidFile();
        $caseId = $mine->json('case_id');
        $body = ['name' => 'Synthetic Name'];

        sidSeal(null, $caseId, $body)->assertNotFound()->assertJsonPath('message', __('api.case.not_found', [], 'en'));
        sidSeal('r.wrong', $caseId, $body)->assertNotFound();
        sidSeal($theirs->json('proof'), $caseId, $body)->assertNotFound();

        expect(fn () => app(SealCaseIdentity::class)->seal($caseId, 'r.wrong', new ConfidentialIdentity('Synthetic Name')))->toThrow(CaseNotFound::class)
            ->and(sidCase($caseId)->identity_mode)->toBe('anonymous')
            ->and(sidVault($caseId))->toBeNull()
            ->and(sidEvents($caseId))->toBe([]);
    });
});

it('refuses a case that is already confidential or identified, or closed', function () {
    sidAsCitizen(function () {
        $twice = sidFile();
        $identified = sidFile();
        $closed = sidFile();
        $resolved = sidFile();
        sidSeal($twice->json('proof'), $twice->json('case_id'), ['name' => 'Synthetic Name'])->assertNoContent();
        sidSet($identified->json('case_id'), "identity_mode = 'identified', filer_ref = gen_random_uuid()");
        sidSet($closed->json('case_id'), "state = 'closed', closure_reason = 'withdrawn', closed_at = now()");
        sidSet($resolved->json('case_id'), "state = 'resolved'");

        sidSeal($twice->json('proof'), $twice->json('case_id'), ['name' => 'Synthetic Second'])
            ->assertConflict()->assertJsonPath('message', __('api.case.not_now', [], 'en'));
        sidSeal($identified->json('proof'), $identified->json('case_id'), ['name' => 'Synthetic Name'])->assertConflict();
        sidSeal($closed->json('proof'), $closed->json('case_id'), ['name' => 'Synthetic Name'])->assertConflict();
        sidSeal($resolved->json('proof'), $resolved->json('case_id'), ['name' => 'Synthetic Name'])->assertNoContent();

        expect(fn () => app(SealCaseIdentity::class)->seal($closed->json('case_id'), $closed->json('proof'), new ConfidentialIdentity('Synthetic Name')))
            ->toThrow(TransitionNotAllowed::class)
            ->and(sidEvents($twice->json('case_id')))->toHaveCount(1)
            ->and(sidAsOwner(fn () => DB::scalar('SELECT count(*) FROM identity.vault_entries WHERE case_id = ?', [$twice->json('case_id')])))->toBe(1)
            ->and(sidVault($identified->json('case_id')))->toBeNull()
            ->and(sidCase($closed->json('case_id'))->identity_mode)->toBe('anonymous')
            ->and(sidCase($resolved->json('case_id'))->identity_mode)->toBe('confidential');
    });
});

it('treats a tombstoned case as not found', function () {
    sidAsCitizen(function () {
        $filed = sidFile();
        $caseId = $filed->json('case_id');
        sidAsOwner(fn () => DB::update("UPDATE cases.cases SET description = NULL, description_language = NULL, incident_date = NULL, woreda_id = NULL, kebele_id = NULL, map_point = NULL, notice_tag = NULL, flags = '{}', tombstoned_at = now() WHERE id = ?", [$caseId]));

        expect(sidCall($caseId, $filed->json('proof'), ['name_enc' => SID_SEALED, 'wrapped_dek' => 'x']))->toBe('P0002')
            ->and(sidCase($caseId)->identity_mode)->toBe('anonymous');
    });
});

it('refuses sealed values that are missing or malformed', function (mixed $vault) {
    sidAsCitizen(function () use ($vault) {
        $filed = sidFile();

        expect(sidCall($filed->json('case_id'), $filed->json('proof'), $vault))->toBe('22023')
            ->and(sidCase($filed->json('case_id'))->identity_mode)->toBe('anonymous');
    });
})->with([
    'not an object' => [[SID_SEALED]],
    'no name' => [['wrapped_dek' => 'x']],
    'a name in clear' => [['name_enc' => 'Synthetic Name', 'wrapped_dek' => 'x']],
    'no key' => [['name_enc' => SID_SEALED]],
    'an empty key' => [['name_enc' => SID_SEALED, 'wrapped_dek' => '']],
    'a contact that is not an object' => [['name_enc' => SID_SEALED, 'wrapped_dek' => 'x', 'contact' => 'x']],
    'a contact on another channel' => [['name_enc' => SID_SEALED, 'wrapped_dek' => 'x', 'contact' => ['channel' => 'push', 'contact_enc' => SID_SEALED, 'wrapped_dek' => 'x']]],
    'a contact in clear' => [['name_enc' => SID_SEALED, 'wrapped_dek' => 'x', 'contact' => ['channel' => 'sms', 'contact_enc' => '0911223344', 'wrapped_dek' => 'x']]],
    'a contact with no key' => [['name_enc' => SID_SEALED, 'wrapped_dek' => 'x', 'contact' => ['channel' => 'sms', 'contact_enc' => SID_SEALED, 'wrapped_dek' => '']]],
]);

it('refuses a name or contact the API cannot take', function (array $body, string $field) {
    sidAsCitizen(function () use ($body, $field) {
        $filed = sidFile();

        sidSeal($filed->json('proof'), $filed->json('case_id'), $body)->assertUnprocessable()->assertJsonValidationErrors($field);
        expect(sidCase($filed->json('case_id'))->identity_mode)->toBe('anonymous');
    });
})->with([
    'no name' => [[], 'name'],
    'a blank name' => [['name' => '   '], 'name'],
    'a name too long' => [['name' => str_repeat('x', 201)], 'name'],
    'a represented person too long' => [['name' => 'Synthetic', 'represented_person' => str_repeat('x', 201)], 'represented_person'],
    'a foreign phone number' => [['name' => 'Synthetic', 'contact_channel' => 'sms', 'contact' => '+44 20 7946 0000'], 'name'],
    'a contact without its channel' => [['name' => 'Synthetic', 'contact' => '0911223344'], 'contact_channel'],
    'a channel without its contact' => [['name' => 'Synthetic', 'contact_channel' => 'sms'], 'contact'],
    'an unknown channel' => [['name' => 'Synthetic', 'contact_channel' => 'push', 'contact' => 'x'], 'contact_channel'],
    'a contact too long' => [['name' => 'Synthetic', 'contact_channel' => 'email', 'contact' => str_repeat('x', 255)], 'contact'],
]);

it('lets only the citizen role call seal_identity', function () {
    $call = fn () => DB::select("SELECT citizen.seal_identity(gen_random_uuid(), 'r.x', '{}'::jsonb)");

    expect($this->asRole('gms_staff', null, fn () => $this->isDenied($call)))->toBeTrue()
        ->and($this->asRole('gms_worker', null, fn () => $this->isDenied($call)))->toBeTrue()
        ->and(DB::scalar("SELECT has_function_privilege('public', 'citizen.seal_identity(uuid, text, jsonb)', 'EXECUTE')"))->toBeFalse()
        ->and(DB::scalar("SELECT has_function_privilege('gms_citizen', 'citizen.seal_identity(uuid, text, jsonb)', 'EXECUTE')"))->toBeTrue()
        ->and(DB::scalar("SELECT prosecdef FROM pg_proc WHERE oid = 'citizen.seal_identity(uuid, text, jsonb)'::regprocedure"))->toBeTrue();
});
