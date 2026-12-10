<?php

use App\Adapters\KeyManager\LocalKeyManager;
use App\Ports\KeyManager;
use App\Providers\PortServiceProvider;

function localKeys(string $root = 'a-root-key-of-at-least-32-bytes!'): LocalKeyManager
{
    return new LocalKeyManager($root);
}

it('wraps and unwraps a data key, differently each time', function () {
    $keys = localKeys();
    $dataKey = random_bytes(32);

    $first = $keys->wrap('p2-kek', $dataKey);
    $second = $keys->wrap('p2-kek', $dataKey);

    expect($first)->not->toBe($second)->not->toContain($dataKey)
        ->and($keys->unwrap('p2-kek', $first))->toBe($dataKey)
        ->and($keys->unwrap('p2-kek', $second))->toBe($dataKey);
});

it('refuses to unwrap with another key name, another root key or a changed value', function (Closure $attempt) {
    expect($attempt)->toThrow(RuntimeException::class);
})->with([
    'other key name' => fn () => localKeys()->unwrap('vault-kek', localKeys()->wrap('p2-kek', 'k')),
    'other root key' => fn () => localKeys(str_repeat('z', 32))->unwrap('p2-kek', localKeys()->wrap('p2-kek', 'k')),
    'changed value' => fn () => localKeys()->unwrap('p2-kek', substr(localKeys()->wrap('p2-kek', 'k'), 0, -4).'AAAA'),
    'not wrapped at all' => fn () => localKeys()->unwrap('p2-kek', 'plain'),
]);

it('gives a stable MAC per key name, separate from wrapping keys', function () {
    $keys = localKeys();

    expect($keys->hmac('receipt-pepper', 'ABCD'))->toBe($keys->hmac('receipt-pepper', 'ABCD'))
        ->not->toBe($keys->hmac('receipt-pepper', 'ABCE'))
        ->not->toBe($keys->hmac('other-key', 'ABCD'))
        ->not->toBe('local:v1:'.hash('sha256', 'ABCD'))
        ->not->toBe('local:v1:'.hash_hmac('sha256', 'ABCD', 'a-root-key-of-at-least-32-bytes!'));
});

it('fails closed when no adapter is configured', function () {
    config(['gms.key_manager' => null]);
    app()->forgetInstance(KeyManager::class);

    expect(fn () => app(KeyManager::class))->toThrow(RuntimeException::class, 'GMS_KEY_MANAGER');
});

it('refuses the local adapter in production', function () {
    app()->detectEnvironment(fn () => 'production');
    app()->forgetInstance(KeyManager::class);
    (new PortServiceProvider(app()))->register();

    expect(fn () => app(KeyManager::class))->toThrow(RuntimeException::class, 'development and tests only');
});

it('uses the local adapter in tests', function () {
    expect(app(KeyManager::class))->toBeInstanceOf(LocalKeyManager::class);
});

it('signs with Ed25519 per key name, and verifies only its own signatures', function () {
    $keys = new LocalKeyManager(str_repeat('r', 32));
    $other = new LocalKeyManager(str_repeat('s', 32));
    $signature = $keys->sign('audit-anchor', 'synthetic statement');

    expect($signature)->toStartWith('local:v1:')
        ->and($keys->verify('audit-anchor', 'synthetic statement', $signature))->toBeTrue()
        ->and($keys->verify('audit-anchor', 'synthetic statement.', $signature))->toBeFalse()
        ->and($keys->verify('other-key', 'synthetic statement', $signature))->toBeFalse()
        ->and($other->verify('audit-anchor', 'synthetic statement', $signature))->toBeFalse()
        ->and($keys->verify('audit-anchor', 'synthetic statement', 'local:v1:AAAA'))->toBeFalse()
        ->and($keys->verify('audit-anchor', 'synthetic statement', 'vault:v1:'.substr($signature, 9)))->toBeFalse()
        ->and(sodium_crypto_sign_verify_detached(
            base64_decode(substr($signature, 9)), 'synthetic statement', base64_decode($keys->publicKey('audit-anchor')),
        ))->toBeTrue()
        ->and($keys->publicKey('audit-anchor'))->toBe($keys->publicKey('audit-anchor'))->not->toBe($keys->publicKey('other-key'));
});
