<?php

use App\Adapters\Fayda\FakeFaydaClient;
use App\Ports\Fayda\FaydaException;
use App\Ports\Fayda\FaydaFlow;
use App\Ports\Fayda\FaydaIdentity;
use App\Ports\Fayda\FaydaUnreachable;
use App\Ports\FaydaClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Fayda sign-in on /api/v1 (issue #388; A05; Q152, Q153), with the fake
| eSignet and as the citizen database role. Synthetic people only.
*/

const FAP_REDIRECT = 'https://citizen.gms.invalid/fayda/callback';

/** Runs $callback as gms_citizen, rolled back at the end. */
function fapAsCitizen(Closure $callback): mixed
{
    return test()->asRole('gms_citizen', null, $callback);
}

function fapStart(bool $withName = false, string $lang = 'en'): TestResponse
{
    return test()->postJson("/api/v1/sign-in/fayda?lang={$lang}", ['use_verified_name' => $withName]);
}

/** The code and state the fake eSignet sends back for this start. */
function fapReturn(TestResponse $start): array
{
    parse_str((string) parse_url((string) $start->json('authorization_url'), PHP_URL_QUERY), $query);

    return ['code' => (string) $query['code'], 'state' => (string) $query['state']];
}

function fapVerify(array $body): TestResponse
{
    return test()->postJson('/api/v1/sign-in/fayda/verify?lang=en', $body);
}

/** The accounts, as the owner sees them. */
function fapAccounts(): array
{
    DB::statement('SET LOCAL ROLE NONE');
    $rows = DB::select('SELECT kind, preferred_locale, display_name_enc FROM identity.citizen_accounts ORDER BY created_at');
    DB::statement('SET LOCAL ROLE gms_citizen');

    return $rows;
}

/** Turns citizen.fayda_sign_in on, as an administrator does in D13: the flag is off at launch (Q93). */
function fapFlagOn(): void
{
    DB::update(
        "UPDATE config.feature_flags SET enabled = true, changed_by = ?, changed_at = now() WHERE key = 'citizen.fayda_sign_in'",
        [test()->staff('Administrator Fap')],
    );
}

beforeEach(function () {
    fapFlagOn();
    config(['gms.fayda.redirect_uri' => FAP_REDIRECT]);
    app()->instance(FaydaClient::class, new FakeFaydaClient);
});

it('signs in with Fayda: the eSignet address and a sealed flow, then a session for the code', function () {
    fapAsCitizen(function () {
        $start = fapStart(withName: true, lang: 'har');
        $start->assertOk();

        expect(array_keys($start->json()))->toBe(['authorization_url', 'flow', 'expires_at'])
            ->and($start->json('authorization_url'))->toStartWith(FAP_REDIRECT.'?')
            ->and($start->headers->get('Cache-Control'))->toContain('no-store');

        $verified = fapVerify(['flow' => $start->json('flow'), ...fapReturn($start)]);
        $verified->assertOk();
        $token = $verified->json('session');

        expect(array_keys($verified->json()))->toBe(['session', 'expires_at'])
            ->and($token)->toMatch('/^[0-9a-f]{64}$/')
            ->and($verified->headers->get('Cache-Control'))->toContain('no-store')
            ->and(fapAccounts()[0]->kind)->toBe('fayda')
            ->and(fapAccounts()[0]->preferred_locale)->toBe('har');

        $this->withToken($token)->getJson('/api/v1/account/name')->assertOk()->assertExactJson(['name' => 'Synthetic Fayda Person']);
        $this->withToken($token)->getJson('/api/v1/account/sign-ins')->assertOk()->assertJsonCount(1, 'sign_ins');
    });
});

it('keeps no name unless the citizen asks to use their verified name', function () {
    fapAsCitizen(function () {
        $start = fapStart();
        $token = fapVerify(['flow' => $start->json('flow'), ...fapReturn($start)])->assertOk()->json('session');

        $this->withToken($token)->getJson('/api/v1/account/name')->assertOk()->assertExactJson(['name' => null]);
    });
});

it('answers 401 for a sign-in that cannot finish, and signs no one in', function (string $case) {
    fapAsCitizen(function () use ($case) {
        $start = fapStart();
        $back = fapReturn($start);
        $body = match ($case) {
            'a wrong state' => ['flow' => $start->json('flow'), 'code' => $back['code'], 'state' => 'not-the-state'],
            'a changed flow' => ['flow' => $start->json('flow').'x', ...$back],
            'a refused code' => ['flow' => $start->json('flow'), 'code' => 'not-a-fake-code', 'state' => $back['state']],
        };

        $refused = fapVerify($body)->assertUnauthorized()->assertJsonPath('message', __('api.sign_in.fayda_failed', [], 'en'));

        expect($refused->headers->get('Cache-Control'))->toContain('no-store')
            ->and(fapAccounts())->toBe([]);
    });
})->with(['a wrong state', 'a changed flow', 'a refused code']);

it('refuses a missing or odd field', function () {
    fapAsCitizen(function () {
        $start = fapStart();
        $back = fapReturn($start);

        $this->postJson('/api/v1/sign-in/fayda')->assertUnprocessable()->assertJsonValidationErrors('use_verified_name');
        $this->postJson('/api/v1/sign-in/fayda', ['use_verified_name' => 'perhaps'])->assertUnprocessable()->assertJsonValidationErrors('use_verified_name');
        fapVerify([])->assertUnprocessable()->assertJsonValidationErrors(['flow', 'code', 'state']);
        fapVerify(['flow' => str_repeat('a', 4097), ...$back])->assertUnprocessable()->assertJsonValidationErrors('flow');
        fapVerify(['flow' => $start->json('flow'), 'code' => str_repeat('a', 2049), 'state' => $back['state']])->assertUnprocessable()->assertJsonValidationErrors('code');
        fapVerify(['flow' => $start->json('flow'), 'code' => $back['code'], 'state' => str_repeat('a', 257)])->assertUnprocessable()->assertJsonValidationErrors('state');

        expect(fapAccounts())->toBe([]);
    });
});

it('answers 503 on a site without Fayda', function () {
    fapAsCitizen(function () {
        $start = fapStart();
        config(['gms.fayda.redirect_uri' => null]);

        $off = fapStart()->assertStatus(503)->assertJsonPath('message', __('api.sign_in.fayda_unavailable', [], 'en'));
        fapVerify(['flow' => $start->json('flow'), ...fapReturn($start)])->assertStatus(503);

        expect($off->headers->get('Cache-Control'))->toContain('no-store')
            ->and(fapAccounts())->toBe([]);
    });
});

/** A Fayda client that sends the citizen on like the fake, and whose eSignet throws $down on the step named (issue #840). */
function fapDown(string $step, FaydaException $down): FaydaClient
{
    return new class($step, $down) implements FaydaClient
    {
        public function __construct(private readonly string $step, private readonly FaydaException $down) {}

        public function isConfigured(): bool
        {
            return true;
        }

        public function authorizationUrl(FaydaFlow $flow, string $redirectUri, string $locale): string
        {
            if ($this->step === 'start') {
                throw $this->down;
            }

            return (new FakeFaydaClient)->authorizationUrl($flow, $redirectUri, $locale);
        }

        public function exchange(string $code, FaydaFlow $flow, string $redirectUri): FaydaIdentity
        {
            throw $this->down;
        }
    };
}

it('answers 503 at once when eSignet gives no answer or cannot be used, and signs no one in (V16.5.2)', function (string $step, FaydaException $down) {
    fapAsCitizen(function () use ($step, $down) {
        $start = fapStart();
        app()->instance(FaydaClient::class, fapDown($step, $down));

        $answer = $step === 'start' ? fapStart() : fapVerify(['flow' => $start->json('flow'), ...fapReturn($start)]);

        $answer->assertStatus(503)->assertJsonPath('message', __('api.sign_in.fayda_unavailable', [], 'en'));
        expect($answer->headers->get('Cache-Control'))->toContain('no-store')
            ->and(fapAccounts())->toBe([]);
    });
})->with([
    'no answer when starting' => ['start', new FaydaUnreachable('eSignet could not be reached.')],
    'a configuration it cannot use when starting' => ['start', new FaydaException("eSignet's configuration names another issuer.")],
    'no answer when finishing' => ['finish', new FaydaUnreachable('eSignet failed just now and is not asked again for a while.')],
]);

it('still answers 401 when eSignet answers and refuses the code', function () {
    fapAsCitizen(function () {
        $start = fapStart();
        app()->instance(FaydaClient::class, fapDown('finish', new FaydaException('The token endpoint refused the code (400).')));

        fapVerify(['flow' => $start->json('flow'), ...fapReturn($start)])
            ->assertUnauthorized()->assertJsonPath('message', __('api.sign_in.fayda_failed', [], 'en'));
        expect(fapAccounts())->toBe([]);
    });
});
