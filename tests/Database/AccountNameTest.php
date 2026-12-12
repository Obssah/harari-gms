<?php

use App\Actions\Citizen\AccountName;
use App\Domain\Identity\NotSignedIn;
use App\Support\Crypto\FieldCipher;
use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The name on a citizen account, part g (issue #384; DPIA §4.2; Q151),
| answered as the citizen database role. Synthetic numbers and names only.
*/

const ANM_PHONE = '+251911000701';
const ANM_OTHER = '+251711000702';

/** Runs $callback as gms_citizen, rolled back at the end. */
function anmAsCitizen(Closure $callback): mixed
{
    return test()->asRole('gms_citizen', null, $callback);
}

/** Signs $phone in on the API with a right code: the session token. */
function anmSignIn(string $phone): string
{
    $challenge = test()->postJson('/api/v1/sign-in/phone?lang=en', ['phone' => $phone])->assertAccepted()->json('challenge_id');

    DB::statement('SET LOCAL ROLE NONE');
    $row = DB::selectOne('SELECT * FROM identity.otp_challenges WHERE id = ?', [$challenge]);
    DB::statement('SET LOCAL ROLE gms_citizen');
    $code = app(VaultCipher::class)->open($row->wrapped_dek, ['code_enc' => $row->code_enc], VaultCipher::CONTACT_KEK, 'identity.otp_challenges')['code_enc'];

    return test()->postJson('/api/v1/sign-in/phone/verify?lang=en', ['challenge_id' => $challenge, 'code' => $code])->assertOk()->json('session');
}

function anmPut(?string $token, array $body): TestResponse
{
    return ($token === null ? test() : test()->withToken($token))->putJson('/api/v1/account/name?lang=en', $body);
}

function anmGet(?string $token): TestResponse
{
    return ($token === null ? test() : test()->withToken($token))->getJson('/api/v1/account/name?lang=en');
}

/** What the owner sees: the sealed names and the name audit events. */
function anmStored(): object
{
    DB::statement('SET LOCAL ROLE NONE');
    $row = (object) [
        'names' => DB::select('SELECT phone_enc, display_name_enc FROM identity.citizen_accounts ORDER BY created_at'),
        'events' => DB::select("SELECT action, subject, data::text AS data, actor_kind FROM audit.events WHERE action LIKE 'citizen_account.name_%' ORDER BY id"),
        'all' => (string) json_encode(DB::select('SELECT * FROM audit.events')),
    ];
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $row;
}

it('keeps the name the citizen gives, sealed, and audits the change without it', function () {
    anmAsCitizen(function () {
        $token = anmSignIn(ANM_PHONE);
        anmGet($token)->assertOk()->assertExactJson(['name' => null]);

        $set = anmPut($token, ['name' => '  Synthetic Filer Name  ']);
        $set->assertOk()->assertExactJson(['name' => 'Synthetic Filer Name']);
        $got = anmGet($token);
        $got->assertOk()->assertExactJson(['name' => 'Synthetic Filer Name']);
        $stored = anmStored();

        expect($set->headers->get('Cache-Control'))->toContain('no-store')
            ->and($got->headers->get('Cache-Control'))->toContain('no-store')
            ->and($stored->names[0]->display_name_enc)->not->toBeNull()
            ->and($stored->names[0]->display_name_enc)->not->toContain('Synthetic')
            ->and(app(FieldCipher::class)->decrypt($stored->names[0]->display_name_enc, 'identity.citizen_accounts.display_name_enc'))->toBe('Synthetic Filer Name')
            ->and(array_column($stored->events, 'action'))->toBe(['citizen_account.name_set'])
            ->and($stored->events[0]->actor_kind)->toBe('citizen')
            ->and($stored->events[0]->subject)->toStartWith('identity.citizen_accounts:')
            ->and($stored->events[0]->data)->toBe('{}')
            ->and($stored->all)->not->toContain('Synthetic Filer Name');
    });
});

it('keeps a name in Ge\'ez letters, up to 100 characters', function () {
    anmAsCitizen(function () {
        $token = anmSignIn(ANM_PHONE);
        $name = 'ሰላም '.str_repeat('ሀ', 96);

        anmPut($token, ['name' => $name])->assertOk();

        expect(mb_strlen($name))->toBe(100)
            ->and(anmGet($token)->json('name'))->toBe($name);
    });
});

it('clears the name with null or an empty name', function (mixed $empty) {
    anmAsCitizen(function () use ($empty) {
        $token = anmSignIn(ANM_PHONE);
        anmPut($token, ['name' => 'Synthetic Filer Name'])->assertOk();

        anmPut($token, ['name' => $empty])->assertOk()->assertExactJson(['name' => null]);

        expect(anmGet($token)->json('name'))->toBeNull()
            ->and(anmStored()->names[0]->display_name_enc)->toBeNull()
            ->and(array_column(anmStored()->events, 'action'))->toBe(['citizen_account.name_set', 'citizen_account.name_cleared']);
    });
})->with([null, '', '   ']);

it('refuses a missing, long or odd name, and keeps the old one', function (array $body) {
    anmAsCitizen(function () use ($body) {
        $token = anmSignIn(ANM_PHONE);
        anmPut($token, ['name' => 'Synthetic Filer Name'])->assertOk();

        anmPut($token, $body)->assertUnprocessable()->assertJsonValidationErrors('name');

        expect(anmGet($token)->json('name'))->toBe('Synthetic Filer Name')
            ->and(anmStored()->events)->toHaveCount(1);
    });
})->with([
    'missing' => [[]],
    'too long' => [['name' => str_repeat('a', 101)]],
    'a new line' => [['name' => "Synthetic\nName"]],
    'a zero-width joiner' => [['name' => "Synthetic\u{200D}Name"]],
    'a number' => [['name' => 123]],
    'a list' => [['name' => ['Synthetic']]],
]);

it('shows and changes only the signed-in account\'s own name', function () {
    anmAsCitizen(function () {
        $mine = anmSignIn(ANM_PHONE);
        $other = anmSignIn(ANM_OTHER);

        anmPut($mine, ['name' => 'Synthetic Filer Name'])->assertOk();

        expect(anmGet($other)->json('name'))->toBeNull()
            ->and(anmGet($mine)->json('name'))->toBe('Synthetic Filer Name')
            ->and(anmStored()->names[1]->display_name_enc)->toBeNull();
    });
});

it('shows and changes nothing without a live sign-in', function () {
    anmAsCitizen(function () {
        $token = anmSignIn(ANM_PHONE);
        $this->withToken($token)->postJson('/api/v1/sign-out')->assertNoContent();

        $put = anmPut($token, ['name' => 'Synthetic Filer Name'])
            ->assertUnauthorized()->assertJsonPath('message', __('api.account.signed_out', [], 'en'));
        $get = anmGet($token)->assertUnauthorized()->assertJsonPath('message', __('api.account.signed_out', [], 'en'));
        anmGet(null)->assertUnauthorized();
        anmPut(null, ['name' => 'Synthetic Filer Name'])->assertUnauthorized();
        anmPut($token, ['name' => str_repeat('a', 101)])->assertUnauthorized();
        anmGet('not-a-token')->assertUnauthorized();

        expect($put->headers->get('Cache-Control'))->toContain('no-store')
            ->and($get->headers->get('Cache-Control'))->toContain('no-store')
            ->and(anmStored()->names[0]->display_name_enc)->toBeNull()
            ->and(anmStored()->events)->toBe([]);

        $names = app(AccountName::class);
        expect(fn () => $names->set($token, 'Synthetic Filer Name'))->toThrow(NotSignedIn::class)
            ->and(fn () => $names->set('not-a-token', 'Synthetic Filer Name'))->toThrow(NotSignedIn::class)
            ->and(fn () => $names->show($token))->toThrow(NotSignedIn::class)
            ->and(fn () => $names->show(null))->toThrow(NotSignedIn::class);
    });
});

it('lets only the citizen site call the name functions', function (string $role) {
    expect($this->asRole($role, null, fn () => $this->isDenied(fn () => DB::select("SELECT * FROM citizen.account_name('x')"))))->toBeTrue()
        ->and($this->asRole($role, null, fn () => $this->isDenied(fn () => DB::select("SELECT citizen.set_account_name('x', NULL)"))))->toBeTrue();
})->with(['gms_staff', 'gms_worker']);

it('gives the public no execute on the name functions', function () {
    $rows = DB::select(<<<'SQL'
        SELECT p.proname FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
        WHERE n.nspname = 'citizen' AND p.proname IN ('account_name', 'set_account_name')
          AND has_function_privilege('public', p.oid, 'EXECUTE')
        SQL);

    expect($rows)->toBe([]);
});
