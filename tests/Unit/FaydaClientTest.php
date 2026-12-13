<?php

/*
 * Client cases ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:tests/Feature/Membership/FaydaSignInTest.php.
 * Changes (port-list.md part 7): the membership cases are dropped; the fake
 * eSignet is kept; new cases for the GMS claims (DPIA §4.2), the signed
 * userinfo rule and the fake adapter. Synthetic people only.
 */

use App\Adapters\Fayda\EsignetClient;
use App\Adapters\Fayda\FakeFaydaClient;
use App\Ports\Fayda\FaydaException;
use App\Ports\Fayda\FaydaFlow;
use App\Ports\Fayda\FaydaUnreachable;
use App\Ports\FaydaClient;
use App\Providers\PortServiceProvider;
use App\Support\Resilience\CircuitBreaker;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

const ESIGNET = 'https://esignet.example.test';
const FAYDA_CALLBACK = 'https://citizen.gms.invalid/fayda/callback';

/** An RSA key as PEM, made once per run. */
function faydaTestKey(string $which): string
{
    static $keys = [];

    return $keys[$which] ??= EsignetClient::newKey();
}

/** One part of a JWT, as base64url JSON. */
function fdtB64(array $part): string
{
    return rtrim(strtr(base64_encode(json_encode($part, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
}

function faydaClient(string $acrValues = 'mosip:idp:acr:generated-code'): EsignetClient
{
    $path = tempnam(sys_get_temp_dir(), 'gms-fayda-');
    file_put_contents($path, faydaTestKey('gms'));

    return new EsignetClient(['issuer' => ESIGNET, 'client_id' => 'sample-client', 'private_key_path' => $path, 'acr_values' => $acrValues]);
}

/**
 * A fake eSignet: its own key, the OpenID configuration, the key set, and
 * token and userinfo answers.
 *
 * @param  array<string, mixed>  $person  userinfo claims
 * @param  array<string, mixed>  $idToken  id_token claims to change
 * @param  'jwt'|'json'|'other-key'  $userinfo  how userinfo answers
 * @param  (Closure(array<string, mixed>, string): string)|null  $signIdToken  makes the id_token from its claims and eSignet's key, in place of a proper RS256 signature
 * @param  array<string, string>  $configuration  OpenID configuration fields to change
 */
function fakeEsignet(FaydaFlow $flow, array $person = [], array $idToken = [], string $userinfo = 'jwt', ?Closure $signIdToken = null, array $configuration = []): void
{
    $pem = faydaTestKey('esignet');
    $details = openssl_pkey_get_details(openssl_pkey_get_private($pem));
    $b64 = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    $person = ['sub' => 'sample-psut-1', 'name' => 'Sample Fayda Person', 'phone_number' => '+251900000000', ...$person];

    Http::fake([
        ESIGNET.'/.well-known/openid-configuration' => Http::response([
            'issuer' => ESIGNET,
            'authorization_endpoint' => ESIGNET.'/authorize',
            'token_endpoint' => ESIGNET.'/v1/esignet/oauth/v2/token',
            'userinfo_endpoint' => ESIGNET.'/v1/esignet/oidc/userinfo',
            'jwks_uri' => ESIGNET.'/.well-known/jwks.json',
            ...$configuration,
        ]),
        ESIGNET.'/.well-known/jwks.json' => Http::response(['keys' => [[
            'kty' => 'RSA', 'kid' => 'sample-idp-key', 'use' => 'sig', 'alg' => 'RS256',
            'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e']),
        ]]]),
        ESIGNET.'/v1/esignet/oauth/v2/token' => function (HttpRequest $request) use ($pem, $person, $idToken, $flow, $signIdToken) {
            // The GMS proves who it is with a JWT signed by its own key.
            $gms = openssl_pkey_get_details(openssl_pkey_get_private(faydaTestKey('gms')));
            $assertion = (array) JWT::decode((string) $request['client_assertion'], new Key($gms['key'], 'RS256'));
            expect($assertion['iss'])->toBe('sample-client')
                ->and($assertion['aud'])->toBe(ESIGNET.'/v1/esignet/oauth/v2/token')
                ->and($request['code_verifier'])->toBe($flow->verifier)
                ->and($request['redirect_uri'])->toBe(FAYDA_CALLBACK);

            $claims = [
                'iss' => ESIGNET, 'aud' => 'sample-client', 'sub' => $person['sub'], 'nonce' => $flow->nonce,
                'iat' => time(), 'exp' => time() + 300, 'auth_time' => time() - 30, 'acr' => 'mosip:idp:acr:generated-code', ...$idToken,
            ];

            return Http::response([
                'access_token' => 'sample-access-token',
                'token_type' => 'Bearer',
                'id_token' => $signIdToken !== null ? $signIdToken($claims, $pem) : JWT::encode($claims, $pem, 'RS256', 'sample-idp-key'),
            ]);
        },
        ESIGNET.'/v1/esignet/oidc/userinfo' => fn () => match ($userinfo) {
            'json' => Http::response($person),
            'other-key' => Http::response(JWT::encode($person, faydaTestKey('other'), 'RS256', 'sample-idp-key'), 200, ['Content-Type' => 'application/jwt']),
            default => Http::response(JWT::encode($person, $pem, 'RS256', 'sample-idp-key'), 200, ['Content-Type' => 'application/jwt']),
        },
    ]);
}

it('stays closed until it is configured', function () {
    $client = new EsignetClient(['issuer' => ESIGNET, 'client_id' => 'sample-client', 'private_key_path' => null]);

    expect($client->isConfigured())->toBeFalse()
        ->and(fn () => $client->authorizationUrl(FaydaFlow::start(false), FAYDA_CALLBACK, 'en'))->toThrow(FaydaException::class)
        ->and(app(FaydaClient::class)->isConfigured())->toBeFalse();
});

it('sends the citizen to eSignet with PKCE, asking only for the pairwise sub', function () {
    $flow = FaydaFlow::start(withName: false);
    fakeEsignet($flow);

    $url = faydaClient()->authorizationUrl($flow, FAYDA_CALLBACK, 'har');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith(ESIGNET.'/authorize?')
        ->and($query['code_challenge'])->toBe(rtrim(strtr(base64_encode(hash('sha256', $flow->verifier, true)), '+/', '-_'), '='))
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and($query['redirect_uri'])->toBe(FAYDA_CALLBACK)
        ->and($query['scope'])->toBe('openid')
        ->and(json_decode($query['claims'], true))->toBe(['userinfo' => [], 'id_token' => []])
        ->and($query['ui_locales'])->toBe('har en')
        ->and($url)->not->toContain('phone');
});

it('asks for the name only when the citizen chose to use their verified name', function () {
    $flow = FaydaFlow::start(withName: true);
    fakeEsignet($flow);

    parse_str((string) parse_url(faydaClient()->authorizationUrl($flow, FAYDA_CALLBACK, 'en'), PHP_URL_QUERY), $query);

    expect($query['scope'])->toBe('openid profile')
        ->and(json_decode($query['claims'], true)['userinfo'])->toBe(['name' => ['essential' => false]]);
});

it('returns only the sub, and the name only if it was asked for', function (bool $withName, ?string $name) {
    $flow = FaydaFlow::start($withName);
    fakeEsignet($flow);

    $identity = faydaClient()->exchange('sample-code', $flow, FAYDA_CALLBACK);

    expect($identity->sub)->toBe('sample-psut-1')
        ->and($identity->name)->toBe($name)
        ->and(get_object_vars($identity))->toHaveKeys(['sub', 'name'])->toHaveCount(2);
})->with([
    'without the name' => [false, null],
    'with the name' => [true, 'Sample Fayda Person'],
]);

it('refuses a token answer that does not belong to this sign-in', function (array $idToken) {
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow, idToken: $idToken);

    expect(fn () => faydaClient()->exchange('sample-code', $flow, FAYDA_CALLBACK))
        ->toThrow(FaydaException::class, 'not for this sign-in');
})->with([
    'replayed nonce' => [['nonce' => 'replayed']],
    'other issuer' => [['iss' => 'https://other.example.test']],
    'other audience' => [['aud' => 'other-client']],
    'empty subject' => [['sub' => '']],
]);

it('refuses an id_token that shows another kind of sign-in, or none (TM-3.4)', function (array $idToken) {
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow, idToken: $idToken);

    expect(fn () => faydaClient()->exchange('sample-code', $flow, FAYDA_CALLBACK))
        ->toThrow(FaydaException::class, 'not show a sign-in of the kind asked for');
})->with([
    'another kind' => [['acr' => 'mosip:idp:acr:password']],
    'a longer name that starts the same' => [['acr' => 'mosip:idp:acr:generated-code-x']],
    'none' => [['acr' => null]],
    'not text' => [['acr' => ['mosip:idp:acr:generated-code']]],
]);

it('takes any of the kinds asked for, and asks for exactly those', function () {
    $client = faydaClient(' mosip:idp:acr:biometrics  mosip:idp:acr:generated-code ');
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow, idToken: ['acr' => 'mosip:idp:acr:biometrics']);

    parse_str((string) parse_url($client->authorizationUrl($flow, FAYDA_CALLBACK, 'om'), PHP_URL_QUERY), $query);
    expect($query['acr_values'])->toBe('mosip:idp:acr:biometrics mosip:idp:acr:generated-code')
        ->and($client->exchange('sample-code', $flow, FAYDA_CALLBACK)->sub)->toBe('sample-psut-1');
});

it('asks eSignet for a sign-in at most 5 minutes old (V7.6)', function () {
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow);

    parse_str((string) parse_url(faydaClient()->authorizationUrl($flow, FAYDA_CALLBACK, 'en'), PHP_URL_QUERY), $query);

    expect($query['max_age'])->toBe('300')
        ->and(EsignetClient::MAX_AGE)->toBe(300);
});

it('refuses an id_token without a recent sign-in time (V7.6, V6.8.4)', function (Closure $authTime) {
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow, idToken: ['auth_time' => $authTime()]);

    expect(fn () => faydaClient()->exchange('sample-code', $flow, FAYDA_CALLBACK))
        ->toThrow(FaydaException::class, 'not show a recent sign-in');
    // Nothing past the id_token was asked for.
    Http::assertNotSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/userinfo'));
})->with([
    'none' => [fn () => null],
    'as text' => [fn () => (string) time()],
    'a second too old' => [fn () => time() - EsignetClient::MAX_AGE - EsignetClient::LEEWAY - 1],
    'an hour old' => [fn () => time() - 3600],
    'in the future' => [fn () => time() + EsignetClient::LEEWAY + 5],
]);

it('takes a sign-in time just inside the limit', function () {
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow, idToken: ['auth_time' => time() - EsignetClient::MAX_AGE - EsignetClient::LEEWAY + 5]);

    expect(faydaClient()->exchange('sample-code', $flow, FAYDA_CALLBACK)->sub)->toBe('sample-psut-1');
});

it('refuses an expired id_token', function () {
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow, idToken: ['iat' => time() - 900, 'exp' => time() - 600]);

    expect(fn () => faydaClient()->exchange('sample-code', $flow, FAYDA_CALLBACK))->toThrow(FaydaException::class, 'failed its check');
});

it('refuses userinfo for someone else, unsigned, or signed with another key', function (array $person, string $userinfo, string $message) {
    $flow = FaydaFlow::start(true);
    // The id_token is always for sample-psut-1; only userinfo changes.
    fakeEsignet($flow, person: $person, idToken: ['sub' => 'sample-psut-1'], userinfo: $userinfo);

    expect(fn () => faydaClient()->exchange('sample-code', $flow, FAYDA_CALLBACK))->toThrow(FaydaException::class, $message);
})->with([
    'someone else' => [['sub' => 'sample-psut-2'], 'jwt', 'someone else'],
    'unsigned JSON' => [[], 'json', 'not signed'],
    'another key' => [[], 'other-key', 'failed its check'],
]);

it('refuses an id_token that is unsigned, re-signed, signed with another key or by another algorithm, or changed after signing', function (Closure $sign) {
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow, signIdToken: $sign);

    expect(fn () => faydaClient()->exchange('sample-code', $flow, FAYDA_CALLBACK))->toThrow(FaydaException::class, 'failed its check');
    // Nothing past the id_token was asked for.
    Http::assertNotSent(fn (HttpRequest $request): bool => str_ends_with($request->url(), '/userinfo'));
})->with([
    'alg none, no signature' => [fn (array $claims): string => fdtB64(['alg' => 'none', 'typ' => 'JWT']).'.'.fdtB64($claims).'.'],
    'another key, same kid' => [fn (array $claims): string => JWT::encode($claims, faydaTestKey('other'), 'RS256', 'sample-idp-key')],
    'HS256 keyed with eSignet\'s public key' => [fn (array $claims, string $pem): string => JWT::encode($claims, (string) openssl_pkey_get_details(openssl_pkey_get_private($pem))['key'], 'HS256', 'sample-idp-key')],
    'RS512 by eSignet\'s key' => [fn (array $claims, string $pem): string => JWT::encode($claims, $pem, 'RS512', 'sample-idp-key')],
    'claims changed after signing' => [function (array $claims, string $pem): string {
        [$header, , $signature] = explode('.', JWT::encode($claims, $pem, 'RS256', 'sample-idp-key'));

        return $header.'.'.fdtB64([...$claims, 'sub' => 'sample-psut-2']).'.'.$signature;
    }],
]);

it('reads the key set again once for a key it does not know, then refuses a token signed with it', function () {
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow, signIdToken: fn (array $claims): string => JWT::encode($claims, faydaTestKey('other'), 'RS256', 'unknown-key'));

    expect(fn () => faydaClient()->exchange('sample-code', $flow, FAYDA_CALLBACK))->toThrow(FaydaException::class, 'failed its check');
    Http::assertSentCount(4); // configuration, token, and the key set twice
});

it('accepts the id_token eSignet signed, so the refusals above are not a closed door', function () {
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow, signIdToken: fn (array $claims, string $pem): string => JWT::encode($claims, $pem, 'RS256', 'sample-idp-key'));

    expect(faydaClient()->exchange('sample-code', $flow, FAYDA_CALLBACK)->sub)->toBe('sample-psut-1');
});

it('uses eSignet\'s configuration only when it names the configured issuer (V10.5)', function (string $issuer) {
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow, configuration: ['issuer' => $issuer, 'authorization_endpoint' => 'https://other.example.test/authorize']);

    expect(fn () => faydaClient()->authorizationUrl($flow, FAYDA_CALLBACK, 'en'))
        ->toThrow(FaydaException::class, 'names another issuer');
    Http::assertSentCount(1); // the configuration only
})->with([
    'another host' => ['https://other.example.test'],
    'another path' => [ESIGNET.'/v1'],
    'plain HTTP' => ['http://esignet.example.test'],
]);

it('uses eSignet\'s configuration only when every endpoint is HTTPS (V10.5)', function (string $field) {
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow, configuration: [$field => 'http://esignet.example.test/'.$field]);

    expect(fn () => faydaClient()->authorizationUrl($flow, FAYDA_CALLBACK, 'en'))
        ->toThrow(FaydaException::class, "gives a {$field} that is not HTTPS");
})->with(['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint', 'jwks_uri']);

it('reads the configuration again after a refused one, so a bad answer is not kept', function () {
    $flow = FaydaFlow::start(false);
    fakeEsignet($flow, configuration: ['issuer' => 'https://other.example.test']);
    expect(fn () => faydaClient()->authorizationUrl($flow, FAYDA_CALLBACK, 'en'))->toThrow(FaydaException::class);

    Http::swap(new Factory);
    fakeEsignet($flow);
    expect(faydaClient()->authorizationUrl($flow, FAYDA_CALLBACK, 'en'))->toStartWith(ESIGNET.'/authorize?');
});

it('compares the callback state in constant time', function () {
    $flow = FaydaFlow::start(false);

    expect($flow->matchesState($flow->state))->toBeTrue()
        ->and($flow->matchesState('forged'))->toBeFalse();
});

it('publishes the public half of the key with its RFC 7638 thumbprint, never the private half', function () {
    $jwk = faydaClient()->publicJwk();

    expect($jwk)->toHaveKeys(['kty', 'use', 'alg', 'kid', 'n', 'e'])->not->toHaveKey('d')
        ->and($jwk['kid'])->toBe(rtrim(strtr(base64_encode(hash('sha256', '{"e":"'.$jwk['e'].'","kty":"RSA","n":"'.$jwk['n'].'"}', true)), '+/', '-_'), '='));
});

it('offers a fake for tests and staging, refused in production', function () {
    config(['gms.fayda.adapter' => 'fake']);
    app()->forgetInstance(FaydaClient::class);

    $fake = app(FaydaClient::class);
    $flow = FaydaFlow::start(false);
    parse_str((string) parse_url($fake->authorizationUrl($flow, FAYDA_CALLBACK, 'en'), PHP_URL_QUERY), $query);

    expect($fake)->toBeInstanceOf(FakeFaydaClient::class)
        ->and($fake->exchange($query['code'], $flow, FAYDA_CALLBACK)->sub)->toBe('synthetic-person-1')
        ->and($flow->matchesState($query['state']))->toBeTrue();

    app()->detectEnvironment(fn () => 'production');
    app()->forgetInstance(FaydaClient::class);
    (new PortServiceProvider(app()))->register();

    expect(fn () => app(FaydaClient::class))->toThrow(RuntimeException::class, 'tests and staging only');
});

/** An eSignet whose configuration answers and whose token endpoint answers $token (issue #840). */
function fbkEsignet(Closure $token): void
{
    Http::fake([
        ESIGNET.'/.well-known/openid-configuration' => Http::response([
            'issuer' => ESIGNET,
            'authorization_endpoint' => ESIGNET.'/authorize',
            'token_endpoint' => ESIGNET.'/token',
            'userinfo_endpoint' => ESIGNET.'/userinfo',
            'jwks_uri' => ESIGNET.'/jwks.json',
        ]),
        ESIGNET.'/token' => $token(),
    ]);
}

/** What exchange() threw, so that the exact class can be compared. */
function fbkThrown(EsignetClient $client, FaydaFlow $flow): ?Throwable
{
    try {
        $client->exchange('sample-code', $flow, FAYDA_CALLBACK);
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

it('stops asking eSignet after 5 calls in a row get no answer, answers at once for a minute, then tries once more (V16.5.2)', function () {
    Http::fake(['*' => Http::failedConnection()]);
    $client = faydaClient();
    $flow = FaydaFlow::start(false);

    for ($i = 0; $i < 5; $i++) {
        expect(fn () => $client->authorizationUrl($flow, FAYDA_CALLBACK, 'en'))->toThrow(FaydaUnreachable::class, 'could not be reached');
    }
    Http::assertSentCount(5);

    expect(fn () => $client->authorizationUrl($flow, FAYDA_CALLBACK, 'en'))->toThrow(FaydaUnreachable::class, 'not asked again for a while');
    $this->travel(59)->seconds();
    expect(fn () => $client->authorizationUrl($flow, FAYDA_CALLBACK, 'en'))->toThrow(FaydaUnreachable::class, 'not asked again for a while');
    Http::assertSentCount(5);

    $this->travel(1)->seconds();
    Http::swap(new Factory);
    fakeEsignet($flow);
    expect($client->authorizationUrl($flow, FAYDA_CALLBACK, 'en'))->toStartWith(ESIGNET.'/authorize?')
        ->and((new CircuitBreaker('fayda', 5, 60))->allows())->toBeTrue();
});

it('counts a timeout or eSignet\'s own server error as no answer (V16.5.2)', function (Closure $token) {
    fbkEsignet($token);
    $client = faydaClient();
    $flow = FaydaFlow::start(false);

    for ($i = 0; $i < 5; $i++) {
        expect(fbkThrown($client, $flow))->toBeInstanceOf(FaydaUnreachable::class);
    }

    expect(fbkThrown($client, $flow)?->getMessage())->toBe('eSignet failed just now and is not asked again for a while.');
})->with([
    'no connection' => fn () => fn () => Http::failedConnection(),
    'a 500' => fn () => fn () => Http::response('', 500),
    'a 503' => fn () => fn () => Http::response('', 503),
]);

it('never counts a refusal that anyone can cause, so no one can shut Fayda sign-in for everyone (V16.5.2)', function () {
    fbkEsignet(fn () => Http::response(['error' => 'invalid_grant'], 400));
    $client = faydaClient();
    $flow = FaydaFlow::start(false);

    for ($i = 0; $i < 20; $i++) {
        $thrown = fbkThrown($client, $flow);
        expect($thrown)->toBeInstanceOf(FaydaException::class)->not->toBeInstanceOf(FaydaUnreachable::class)
            ->and($thrown?->getMessage())->toBe('The token endpoint refused the code (400).');
    }

    expect((new CircuitBreaker('fayda', 5, 60))->allows())->toBeTrue();
});

it('takes the limit and the pause from the settings', function () {
    Http::fake(['*' => Http::failedConnection()]);
    $path = tempnam(sys_get_temp_dir(), 'gms-fayda-');
    file_put_contents($path, faydaTestKey('gms'));
    $client = new EsignetClient(['issuer' => ESIGNET, 'client_id' => 'sample-client', 'private_key_path' => $path, 'breaker_failures' => 2, 'breaker_seconds' => 10]);
    $flow = FaydaFlow::start(false);

    expect(fn () => $client->authorizationUrl($flow, FAYDA_CALLBACK, 'en'))->toThrow(FaydaUnreachable::class, 'could not be reached')
        ->and(fn () => $client->authorizationUrl($flow, FAYDA_CALLBACK, 'en'))->toThrow(FaydaUnreachable::class, 'could not be reached')
        ->and(fn () => $client->authorizationUrl($flow, FAYDA_CALLBACK, 'en'))->toThrow(FaydaUnreachable::class, 'not asked again');

    $this->travel(10)->seconds();
    expect(fn () => $client->authorizationUrl($flow, FAYDA_CALLBACK, 'en'))->toThrow(FaydaUnreachable::class, 'could not be reached');
    Http::assertSentCount(3);
    expect(config('gms.fayda.breaker_failures'))->toBe(5)
        ->and(config('gms.fayda.breaker_seconds'))->toBe(60);
});
