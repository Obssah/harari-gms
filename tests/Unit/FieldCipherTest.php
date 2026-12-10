<?php

use App\Support\Crypto\FieldCipher;
use App\Support\Crypto\P2Encrypted;
use Illuminate\Database\Eloquent\Model;

const P2_CONTEXT = 'access.staff_users.app_authentication_secret_enc';

it('round-trips a value, with a different envelope each time', function () {
    $cipher = app(FieldCipher::class);

    $first = $cipher->encrypt('JBSWY3DPEHPK3PXP', P2_CONTEXT);
    $second = $cipher->encrypt('JBSWY3DPEHPK3PXP', P2_CONTEXT);

    expect($first)->toStartWith('p2v1.')->not->toContain('JBSWY3DPEHPK3PXP')->not->toBe($second)
        ->and($cipher->decrypt($first, P2_CONTEXT))->toBe('JBSWY3DPEHPK3PXP')
        ->and($cipher->decrypt($second, P2_CONTEXT))->toBe('JBSWY3DPEHPK3PXP');
});

it('does not decrypt in another column', function () {
    $cipher = app(FieldCipher::class);
    $envelope = $cipher->encrypt('secret', P2_CONTEXT);

    expect(fn () => $cipher->decrypt($envelope, 'identity.citizen_accounts.phone_enc'))
        ->toThrow(RuntimeException::class);
});

it('rejects a changed or malformed envelope', function (Closure $change) {
    $cipher = app(FieldCipher::class);
    $envelope = $change($cipher->encrypt('secret', P2_CONTEXT));

    expect(fn () => $cipher->decrypt($envelope, P2_CONTEXT))->toThrow(RuntimeException::class);
})->with([
    'changed ciphertext' => function (string $e) {
        $p = explode('.', $e);
        $p[3] = $p[3] === 'AAAA' ? 'BBBB' : 'AAAA';

        return implode('.', $p);
    },
    'changed tag' => function (string $e) {
        $p = explode('.', $e);
        $p[4] = strrev($p[4]);

        return implode('.', $p);
    },
    'swapped data key' => function (string $e) {
        $p = explode('.', $e);
        $other = explode('.', app(FieldCipher::class)->encrypt('secret', P2_CONTEXT));
        $p[1] = $other[1];

        return implode('.', $p);
    },
    'other version' => fn (string $e) => 'p2v0'.substr($e, 4),
    'too few parts' => fn (string $e) => 'p2v1.abc',
]);

it('encrypts a model attribute in the database and decrypts it on read', function () {
    $model = new class extends Model
    {
        protected $table = 'access.staff_users';

        protected $casts = ['app_authentication_secret_enc' => P2Encrypted::class];
    };

    $model->app_authentication_secret_enc = 'JBSWY3DPEHPK3PXP';

    expect($model->getAttributes()['app_authentication_secret_enc'])->toStartWith('p2v1.')->not->toContain('JBSWY3DPEHPK3PXP')
        ->and($model->app_authentication_secret_enc)->toBe('JBSWY3DPEHPK3PXP');

    $model->app_authentication_secret_enc = null;
    expect($model->getAttributes()['app_authentication_secret_enc'])->toBeNull();
});
