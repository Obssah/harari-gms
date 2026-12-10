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
