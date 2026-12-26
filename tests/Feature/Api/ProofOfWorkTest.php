<?php

use App\Events\RateLimitReached;
use App\Ports\KeyManager;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Event;

/*
| Adaptive proof-of-work on the citizen API (issue #390; ADR-0014; Q154):
| a self-hosted ALTCHA challenge, its solution in X-Altcha, used once, and
| the switch per route. The guarded routes answer 422 to an empty body, so
| a 422 means the check let the request through.
*/

beforeEach(function () {
    config(['gms.proof_of_work.maxnumber' => 300, 'gms.proof_of_work.mode' => 'always']);
});

/** @param array<string, mixed> $challenge */
function powSolve(array $challenge): int
{
    for ($number = 0; $number <= $challenge['maxnumber']; $number++) {
        if (hash('sha256', $challenge['salt'].$number) === $challenge['challenge']) {
            return $number;
        }
    }

    throw new RuntimeException('No solution.');
}

/** @param array<string, mixed> $fields */
function powPayload(array $fields): string
{
    return base64_encode(json_encode($fields, JSON_THROW_ON_ERROR));
}

/** @return array<string, mixed> */
function powSolved(): array
{
    $challenge = test()->getJson('/api/v1/challenge')->assertOk()->json();

    return [
        'algorithm' => $challenge['algorithm'],
        'challenge' => $challenge['challenge'],
        'number' => powSolve($challenge),
        'salt' => $challenge['salt'],
        'signature' => $challenge['signature'],
        'took' => 12,
    ];
}

/** A challenge this site signed, for a number of the test's choosing. */
function powSigned(string $salt, int $number): string
{
    $challenge = hash('sha256', $salt.$number);

    return powPayload([
        'algorithm' => 'SHA-256',
        'challenge' => $challenge,
        'number' => $number,
        'salt' => $salt,
        'signature' => app(KeyManager::class)->hmac('proof-of-work', $challenge),
    ]);
}

function powSalt(int $minutes = 10): string
{
    return str_repeat('ab', 12).'?expires='.now()->addMinutes($minutes)->getTimestamp();
}

it('gives a fresh ALTCHA challenge that is never cached and ends after the set minutes', function () {
    config(['gms.proof_of_work.ttl_minutes' => 7]);
    // One clock for the challenge and the check, so a second boundary between them cannot fail the test.
    $this->freezeTime();

    $response = $this->getJson('/api/v1/challenge')->assertOk();
    $challenge = $response->json();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(array_keys($challenge))->toBe(['algorithm', 'challenge', 'maxnumber', 'salt', 'signature'])
        ->and($challenge['algorithm'])->toBe('SHA-256')
        ->and($challenge['maxnumber'])->toBe(300)
        ->and($challenge['salt'])->toMatch('/^[0-9a-f]{24}\?expires='.now()->addMinutes(7)->getTimestamp().'$/')
        ->and($challenge['signature'])->toBe(app(KeyManager::class)->hmac('proof-of-work', $challenge['challenge']))
        ->and(powSolve($challenge))->toBeLessThanOrEqual(300)
        ->and($this->getJson('/api/v1/challenge')->json('salt'))->not->toBe($challenge['salt']);
});

it('makes every challenge solvable within maxnumber', function () {
    config(['gms.proof_of_work.maxnumber' => 1]);

    foreach (range(1, 30) as $ignored) {
        expect(powSolve($this->getJson('/api/v1/challenge')->json()))->toBeLessThanOrEqual(1);
    }
});

it('never makes a challenge with a difficulty below 1', function () {
    config(['gms.proof_of_work.maxnumber' => 0]);

    expect($this->getJson('/api/v1/challenge')->json('maxnumber'))->toBe(1);
});

it('asks for the check with 428, in the language asked for, and lets a solved one through', function (string $uri) {
    $this->postJson("{$uri}?lang=en", [])
        ->assertStatus(428)
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('message', __('api.error.proof_needed', [], 'en'));

    $this->postJson($uri, [], ['X-Altcha' => powPayload(powSolved())])->assertUnprocessable();
})->with(['/api/v1/cases', '/api/v1/receipts/open', '/api/v1/sign-in/phone']);

it('uses a solution once', function () {
    $payload = powPayload(powSolved());

    $this->postJson('/api/v1/cases', [], ['X-Altcha' => $payload])->assertUnprocessable();
    $this->postJson('/api/v1/receipts/open', [], ['X-Altcha' => $payload])->assertStatus(428);
});

it('remembers a used solution until its challenge ends', function () {
    $payload = powPayload(powSolved());

    $this->postJson('/api/v1/cases', [], ['X-Altcha' => $payload])->assertUnprocessable();
    $this->travel(9)->minutes();
    $this->postJson('/api/v1/cases', [], ['X-Altcha' => $payload])->assertStatus(428);
});

it('refuses a solution in the second its challenge ends', function () {
    $payload = powSigned(str_repeat('ab', 12).'?expires='.now()->getTimestamp(), 5);

    $this->postJson('/api/v1/cases', [], ['X-Altcha' => $payload])->assertStatus(428);
});

it('refuses a solution after its challenge ends', function () {
    $payload = powPayload(powSolved());
    $this->travel(10)->minutes();

    $this->postJson('/api/v1/cases', [], ['X-Altcha' => $payload])->assertStatus(428);
});

it('accepts a solution one second before its challenge ends', function () {
    // A stopped clock: solving takes time, and once the second turned
    // before the request was checked, so the challenge had ended.
    $this->freezeTime();
    $payload = powSigned(str_repeat('ab', 12).'?expires='.(now()->getTimestamp() + 1), 5);

    $this->postJson('/api/v1/cases', [], ['X-Altcha' => $payload])->assertUnprocessable();
});

it('refuses a solution that does not hold', function (string $case) {
    $good = powSolved();

    $payload = match ($case) {
        'not base64' => '%%%',
        'base64 with stray characters' => substr_replace(powPayload($good), '*', 8, 0),
        'empty' => '',
        'not json' => base64_encode('{"algorithm":'),
        'not an object' => powPayload(['SHA-256']),
        'other algorithm' => powPayload(['algorithm' => 'SHA-512'] + $good),
        'number as text' => powPayload(['number' => (string) $good['number']] + $good),
        'negative number' => powSigned(powSalt(), -1),
        'number above maxnumber' => powSigned(powSalt(), 301),
        'wrong number' => powPayload(['number' => $good['number'] + 1] + $good),
        'challenge not signed' => powPayload(['signature' => str_repeat('0', 64)] + $good),
        'longer expiry in the salt' => powPayload(['salt' => preg_replace('/expires=\d+/', 'expires=9999999999', $good['salt'])] + $good),
        'salt without expiry' => powSigned(str_repeat('ab', 12), 5),
        'salt with extra text' => powSigned(powSalt().'&x=1', 5),
        'salt with text before' => powSigned('x'.powSalt(), 5),
        'missing challenge' => powPayload(array_diff_key($good, ['challenge' => 0])),
        'missing salt' => powPayload(array_diff_key($good, ['salt' => 0])),
        'missing signature' => powPayload(array_diff_key($good, ['signature' => 0])),
        'too deep' => powPayload(['extra' => [[['x']]]] + $good),
    };

    $this->postJson('/api/v1/cases', [], ['X-Altcha' => $payload])->assertStatus(428);
})->with([
    'not base64', 'base64 with stray characters', 'salt with text before', 'empty', 'not json', 'not an object', 'other algorithm', 'number as text', 'negative number',
    'number above maxnumber', 'wrong number', 'challenge not signed', 'longer expiry in the salt', 'salt without expiry',
    'salt with extra text', 'missing challenge', 'missing salt', 'missing signature', 'too deep',
]);

it('accepts a signed solution at maxnumber and at zero', function (int $number) {
    $this->postJson('/api/v1/cases', [], ['X-Altcha' => powSigned(powSalt(), $number)])->assertUnprocessable();
})->with([0, 300]);

it('switches on per route when the minute goes above the threshold', function () {
    config(['gms.proof_of_work.mode' => 'adaptive', 'gms.proof_of_work.threshold_per_minute' => 2]);

    $this->postJson('/api/v1/cases', [])->assertUnprocessable();
    $this->postJson('/api/v1/cases', [])->assertUnprocessable();
    $this->postJson('/api/v1/cases', [])->assertStatus(428);

    // Another route has its own count.
    $this->postJson('/api/v1/receipts/open', [])->assertUnprocessable();

    // A solved challenge still goes through, and the next minute starts again.
    $this->postJson('/api/v1/cases', [], ['X-Altcha' => powPayload(powSolved())])->assertUnprocessable();
    $this->travel(61)->seconds();
    $this->postJson('/api/v1/cases', [])->assertUnprocessable();
});

it('switches on when the edge flags the client', function () {
    config(['gms.proof_of_work.mode' => 'adaptive']);

    $this->postJson('/api/v1/cases', [], ['X-Gms-Challenge' => 'Required'])->assertStatus(428);
    $this->postJson('/api/v1/cases', [], ['X-Gms-Challenge' => 'no'])->assertUnprocessable();
    $this->postJson('/api/v1/cases', [], ['X-Gms-Challenge' => 'required', 'X-Altcha' => powPayload(powSolved())])->assertUnprocessable();
});

it('never asks when it is off, and asks always for an unknown mode', function () {
    config(['gms.proof_of_work.mode' => 'off', 'gms.proof_of_work.threshold_per_minute' => 0]);
    $this->postJson('/api/v1/cases', [], ['X-Gms-Challenge' => 'required'])->assertUnprocessable();

    config(['gms.proof_of_work.mode' => 'sometimes']);
    $this->postJson('/api/v1/cases', [])->assertStatus(428);
});

it('counts per route, with nothing about the client in the key', function () {
    config(['gms.proof_of_work.mode' => 'adaptive']);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->postJson('/api/v1/cases', []);

    $store = app('cache')->store()->getStore();
    $keys = $store instanceof ArrayStore ? array_keys((fn () => $this->storage)->call($store)) : [];

    expect(implode(' ', $keys))->toContain('proof-of-work:filing')
        ->not->toContain('198.51.100.9');
});

it('stops a flood of challenges with 429', function () {
    // The audit write needs the database (tests/Database/RateLimitAuditTest.php).
    Event::fake([RateLimitReached::class]);
    config(['gms.rate_limits.challenge_per_minute' => 1]);

    $this->getJson('/api/v1/challenge')->assertOk();
    $this->getJson('/api/v1/challenge')->assertStatus(429);
    Event::assertDispatchedTimes(RateLimitReached::class, 1);
});
