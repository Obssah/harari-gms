<?php

/*
 * Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Services/Fayda/FaydaClient.php.
 * Changes (port-list.md part 7, DPIA §4.2):
 * - Implements the FaydaClient port; settings come from config('gms.fayda'),
 *   the private key from a file outside the repository, not from
 *   IntegrationSettings.
 * - Claims: scope "openid", plus "profile" and the name claim only when the
 *   citizen asked to use their verified name. No phone_number.
 * - The redirect address is passed in by the caller; locales are the GMS
 *   ones (har, om, am, en).
 * - The userinfo answer must be a JWT signed by eSignet; an unsigned JSON
 *   answer is refused.
 * - Only sub and, if asked for, name are returned.
 * - The id_token's acr must be one of the acr_values asked for (TM-3.4).
 * - max_age is sent, and the id_token's auth_time must be that recent
 *   (ASVS V7.6, V6.8.4; Q231).
 * - eSignet's published configuration must name the configured issuer,
 *   and only HTTPS endpoints (ASVS V10.5; issue #813).
 * - Every call to eSignet goes through a circuit breaker: no answer, a
 *   timeout or eSignet's own server error is FaydaUnreachable and counts
 *   towards opening it; a refusal does not (ASVS V16.5.2; issue #840).
 * Kept: PKCE S256, private_key_jwt, the issuer, audience and nonce checks,
 * the sub match between id_token and userinfo, the JWKS re-read for an
 * unknown key, and the OpenID configuration cache.
 */

namespace App\Adapters\Fayda;

use App\Ports\Fayda\FaydaException;
use App\Ports\Fayda\FaydaFlow;
use App\Ports\Fayda\FaydaIdentity;
use App\Ports\Fayda\FaydaUnreachable;
use App\Ports\FaydaClient;
use App\Support\Resilience\CircuitBreaker;
use Closure;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * OpenID Connect with the authorization code, PKCE (S256) and a client
 * assertion signed with the GMS's own RSA key (private_key_jwt). The
 * id_token and the signed userinfo answer are checked against eSignet's
 * published keys.
 */
final class EsignetClient implements FaydaClient
{
    /** Seconds of clock difference accepted between the GMS and eSignet. */
    public const LEEWAY = 60;

    /**
     * Seconds since the citizen last proved who they are to eSignet, at
     * most. Each Fayda sign-in starts a new GMS session, so eSignet must
     * not sign the citizen in again from an older eSignet session (left
     * open on a shared computer, for one) without asking (Q231).
     */
    public const MAX_AGE = 300;

    /** Failures in a row that stop the GMS asking eSignet, by default (issue #840). */
    public const BREAKER_FAILURES = 5;

    /** Seconds eSignet is not asked after that, by default. */
    public const BREAKER_SECONDS = 60;

    /**
     * @param  array{issuer?: ?string, client_id?: ?string, private_key_path?: ?string, acr_values?: ?string, breaker_failures?: int|string|null, breaker_seconds?: int|string|null}  $config
     */
    public function __construct(private readonly array $config) {}

    public function isConfigured(): bool
    {
        return filled($this->config['issuer'] ?? null)
            && filled($this->config['client_id'] ?? null)
            && $this->privateKey() !== null;
    }

    public function authorizationUrl(FaydaFlow $flow, string $redirectUri, string $locale): string
    {
        $configuration = $this->configuration();
        $userinfo = $flow->withName ? ['name' => ['essential' => false]] : new stdClass;

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirectUri,
            'scope' => $flow->withName ? 'openid profile' : 'openid',
            'state' => $flow->state,
            'nonce' => $flow->nonce,
            'code_challenge' => $flow->challenge(),
            'code_challenge_method' => 'S256',
            'acr_values' => implode(' ', $this->acrValues()),
            'max_age' => self::MAX_AGE,
            'ui_locales' => $locale === 'en' ? 'en' : $locale.' en',
            'claims' => json_encode(['userinfo' => $userinfo, 'id_token' => new stdClass], JSON_THROW_ON_ERROR),
        ], '', '&', PHP_QUERY_RFC3986);

        return $configuration['authorization_endpoint'].'?'.$query;
    }

    public function exchange(string $code, FaydaFlow $flow, string $redirectUri): FaydaIdentity
    {
        $configuration = $this->configuration();
        $clientId = $this->clientId();

        $answer = $this->send(fn (): Response => Http::asForm()->acceptJson()->timeout(15)->post($configuration['token_endpoint'], [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $clientId,
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => $this->clientAssertion($configuration['token_endpoint']),
            'code_verifier' => $flow->verifier,
        ]));
        $idToken = $answer->json('id_token');
        $accessToken = $answer->json('access_token');
        if (! $answer->successful() || ! is_string($idToken) || ! is_string($accessToken)) {
            throw new FaydaException('The token endpoint refused the code ('.$answer->status().').');
        }

        $identity = $this->verify($idToken, $configuration['jwks_uri']);
        $audience = (array) ($identity['aud'] ?? []);
        if (($identity['iss'] ?? null) !== $configuration['issuer'] || ! in_array($clientId, $audience, true)
            || ! is_string($identity['nonce'] ?? null) || ! hash_equals($flow->nonce, $identity['nonce'])
            || ! is_string($identity['sub'] ?? null) || $identity['sub'] === '') {
            throw new FaydaException('The id_token is not for this sign-in.');
        }
        // TM-3.4; OpenID Connect Core 1.0 §3.1.3.7 step 12: the sign-in must be one of the kinds asked for.
        if (! is_string($identity['acr'] ?? null) || ! in_array($identity['acr'], $this->acrValues(), true)) {
            throw new FaydaException('The id_token does not show a sign-in of the kind asked for.');
        }
        // OpenID Connect Core 1.0 §3.1.2.1 and §3.1.3.7 step 13: with max_age asked for, auth_time is required and checked.
        $authTime = $identity['auth_time'] ?? null;
        if (! is_int($authTime) || $authTime < time() - self::MAX_AGE - self::LEEWAY || $authTime > time() + self::LEEWAY) {
            throw new FaydaException('The id_token does not show a recent sign-in.');
        }

        $info = $this->send(fn (): Response => Http::withToken($accessToken)->timeout(15)->get($configuration['userinfo_endpoint']));
        if (! $info->successful()) {
            throw new FaydaException('The userinfo endpoint refused the token ('.$info->status().').');
        }
        $body = trim($info->body());
        if (str_starts_with($body, '{')) {
            throw new FaydaException('The userinfo answer is not signed.');
        }
        $claims = $this->verify($body, $configuration['jwks_uri']);
        if (($claims['sub'] ?? null) !== $identity['sub']) {
            throw new FaydaException('The userinfo answer is for someone else.');
        }

        $name = $flow->withName && is_string($claims['name'] ?? null) && $claims['name'] !== '' ? $claims['name'] : null;

        return new FaydaIdentity($identity['sub'], $name);
    }

    /**
     * eSignet's OpenID configuration, read from its well-known address.
     *
     * @return array{issuer: string, authorization_endpoint: string, token_endpoint: string, userinfo_endpoint: string, jwks_uri: string}
     */
    public function configuration(): array
    {
        if (! $this->isConfigured()) {
            throw new FaydaException('Fayda sign-in is not configured.');
        }

        $base = rtrim((string) ($this->config['issuer'] ?? ''), '/');

        /** @var array{issuer: string, authorization_endpoint: string, token_endpoint: string, userinfo_endpoint: string, jwks_uri: string} */
        return Cache::remember('fayda:configuration:'.hash('sha256', $base), 3600, function () use ($base): array {
            $answer = $this->send(fn (): Response => Http::acceptJson()->timeout(10)->get($base.'/.well-known/openid-configuration'));
            if (! $answer->successful()) {
                throw new FaydaException("eSignet's configuration could not be read ({$answer->status()}).");
            }
            $configuration = $answer->json();

            $wanted = [];
            foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'userinfo_endpoint', 'jwks_uri'] as $field) {
                $value = is_array($configuration) ? ($configuration[$field] ?? null) : null;
                if (! is_string($value) || $value === '') {
                    throw new FaydaException("eSignet's configuration has no {$field}.");
                }
                $wanted[$field] = $value;
            }

            // OpenID Connect Discovery 1.0 §4.3: the issuer in the answer is the one asked, or nothing from it is used.
            if (rtrim($wanted['issuer'], '/') !== $base) {
                throw new FaydaException("eSignet's configuration names another issuer.");
            }
            foreach (['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint', 'jwks_uri'] as $field) {
                if (! str_starts_with($wanted[$field], 'https://')) {
                    throw new FaydaException("eSignet's configuration gives a {$field} that is not HTTPS.");
                }
            }

            return $wanted;
        });
    }

    /**
     * A new RSA key for the GMS, as PEM. The operator stores it outside the
     * repository and points GMS_FAYDA_PRIVATE_KEY_PATH at it.
     */
    public static function newKey(): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        if ($key === false || ! openssl_pkey_export($key, $pem)) {
            throw new FaydaException('No RSA key could be made.');
        }

        return (string) $pem;
    }

    /**
     * The public half of the GMS's key as a JWK, to register with eSignet.
     * Its kid is the RFC 7638 thumbprint.
     *
     * @return array{kty: string, use: string, alg: string, kid: string, n: string, e: string}|null
     */
    public function publicJwk(): ?array
    {
        $pem = $this->privateKey();
        $key = $pem !== null ? openssl_pkey_get_private($pem) : false;
        $details = $key !== false ? openssl_pkey_get_details($key) : false;
        if (! is_array($details) || ! isset($details['rsa']['n'], $details['rsa']['e'])) {
            return null;
        }

        $n = self::base64url((string) $details['rsa']['n']);
        $e = self::base64url((string) $details['rsa']['e']);
        $kid = self::base64url(hash('sha256', '{"e":"'.$e.'","kty":"RSA","n":"'.$n.'"}', true));

        return ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid, 'n' => $n, 'e' => $e];
    }

    /**
     * The authentication context classes asked of eSignet, and the only ones accepted back.
     *
     * @return list<string>
     */
    private function acrValues(): array
    {
        return array_values(array_filter(explode(' ', (string) ($this->config['acr_values'] ?? '')), fn (string $value): bool => $value !== ''));
    }

    private function clientId(): string
    {
        return (string) ($this->config['client_id'] ?? '');
    }

    private function privateKey(): ?string
    {
        $path = $this->config['private_key_path'] ?? null;
        $pem = is_string($path) && $path !== '' && is_readable($path) ? file_get_contents($path) : false;

        return is_string($pem) && str_contains($pem, 'PRIVATE KEY') ? $pem : null;
    }

    private function clientAssertion(string $tokenEndpoint): string
    {
        $clientId = $this->clientId();
        $now = time();

        return JWT::encode([
            'iss' => $clientId,
            'sub' => $clientId,
            'aud' => $tokenEndpoint,
            'iat' => $now,
            'exp' => $now + 300,
            'jti' => Str::random(32),
        ], (string) $this->privateKey(), 'RS256', $this->publicJwk()['kid'] ?? null);
    }

    /**
     * The claims of a JWT signed with one of eSignet's keys. The keys are
     * read again once when the token names a key not seen before.
     *
     * @return array<string, mixed>
     */
    private function verify(string $jwt, string $jwksUri): array
    {
        JWT::$leeway = self::LEEWAY;

        foreach ([false, true] as $fresh) {
            try {
                return json_decode((string) json_encode(JWT::decode($jwt, $this->keys($jwksUri, $fresh))), true, flags: JSON_THROW_ON_ERROR);
            } catch (FaydaUnreachable $e) {
                throw $e;
            } catch (Throwable $e) {
                if ($fresh) {
                    throw new FaydaException('A token from eSignet failed its check: '.$e->getMessage(), previous: $e);
                }
            }
        }

        throw new FaydaException('A token from eSignet failed its check.');
    }

    /**
     * @return array<string, Key>
     */
    private function keys(string $jwksUri, bool $fresh): array
    {
        $cacheKey = 'fayda:jwks:'.hash('sha256', $jwksUri);
        if ($fresh) {
            Cache::forget($cacheKey);
        }

        /** @var array<string, mixed> $set */
        $set = Cache::remember($cacheKey, 3600, function () use ($jwksUri): array {
            $answer = $this->send(fn (): Response => Http::acceptJson()->timeout(10)->get($jwksUri));
            if (! $answer->successful()) {
                throw new FaydaException("eSignet's key set could not be read ({$answer->status()}).");
            }

            return (array) $answer->json();
        });

        return JWK::parseKeySet($set, 'RS256');
    }

    /**
     * One call to eSignet, through the circuit breaker. No answer, a timeout
     * or a 5xx counts as a failure; any other answer, a refusal included, is
     * eSignet answering and is for the caller to judge.
     *
     * @param  Closure(): Response  $request
     *
     * @throws FaydaUnreachable
     */
    private function send(Closure $request): Response
    {
        $breaker = new CircuitBreaker(
            'fayda',
            (int) ($this->config['breaker_failures'] ?? self::BREAKER_FAILURES),
            (int) ($this->config['breaker_seconds'] ?? self::BREAKER_SECONDS),
        );
        if (! $breaker->allows()) {
            throw new FaydaUnreachable('eSignet failed just now and is not asked again for a while.');
        }

        try {
            $answer = $request();
        } catch (ConnectionException $e) {
            $breaker->failed();

            throw new FaydaUnreachable('eSignet could not be reached.', previous: $e);
        }
        if ($answer->serverError()) {
            $breaker->failed();

            throw new FaydaUnreachable("eSignet failed ({$answer->status()}).");
        }
        $breaker->succeeded();

        return $answer;
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
