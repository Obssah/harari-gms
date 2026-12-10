<?php

namespace App\Adapters\KeyManager;

use App\Ports\KeyManager;
use RuntimeException;

/**
 * Development and tests only. Every key is derived from APP_KEY with HKDF,
 * one key per name and purpose, and wrapping uses XChaCha20-Poly1305 with
 * the key name as associated data. It refuses to start in production
 * (App\Providers\PortServiceProvider), where OpenBao holds the keys.
 */
final class LocalKeyManager implements KeyManager
{
    private const PREFIX = 'local:v1:';

    public function __construct(#[\SensitiveParameter] private readonly string $rootKey)
    {
        if (strlen($rootKey) < 32) {
            throw new RuntimeException('The local key manager needs a root key of at least 32 bytes.');
        }
    }

    public function wrap(string $keyName, #[\SensitiveParameter] string $dataKey): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $sealed = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($dataKey, $keyName, $nonce, $this->key('wrap', $keyName));

        return self::PREFIX.base64_encode($nonce.$sealed);
    }

    public function unwrap(string $keyName, string $wrapped): string
    {
        $raw = str_starts_with($wrapped, self::PREFIX)
            ? base64_decode(substr($wrapped, strlen(self::PREFIX)), true)
            : false;

        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            throw new RuntimeException('Not a value wrapped by this key manager.');
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $sealed = substr($raw, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $dataKey = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($sealed, $keyName, $nonce, $this->key('wrap', $keyName));

        if ($dataKey === false) {
            throw new RuntimeException('The wrapped value does not match key '.$keyName.'.');
        }

        return $dataKey;
    }

    public function hmac(string $keyName, #[\SensitiveParameter] string $data): string
    {
        return self::PREFIX.hash_hmac('sha256', $data, $this->key('hmac', $keyName));
    }

    public function sign(string $keyName, string $data): string
    {
        return self::PREFIX.base64_encode(sodium_crypto_sign_detached($data, $this->signingSecret($keyName)));
    }

    public function verify(string $keyName, string $data, string $signature): bool
    {
        $raw = str_starts_with($signature, self::PREFIX)
            ? base64_decode(substr($signature, strlen(self::PREFIX)), true)
            : false;

        return is_string($raw) && strlen($raw) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($raw, $data, $this->signingPublic($keyName));
    }

    public function publicKey(string $keyName): string
    {
        return base64_encode($this->signingPublic($keyName));
    }

    /**
     * @return non-empty-string
     */
    private function signingSecret(string $keyName): string
    {
        return self::nonEmpty(sodium_crypto_sign_secretkey($this->signingPair($keyName)));
    }

    /**
     * @return non-empty-string
     */
    private function signingPublic(string $keyName): string
    {
        return self::nonEmpty(sodium_crypto_sign_publickey($this->signingPair($keyName)));
    }

    /**
     * @return non-empty-string
     */
    private function signingPair(string $keyName): string
    {
        return self::nonEmpty(sodium_crypto_sign_seed_keypair($this->key('sign', $keyName)));
    }

    /**
     * @return non-empty-string
     */
    private function key(string $purpose, string $keyName): string
    {
        return self::nonEmpty(hash_hkdf('sha256', $this->rootKey, 32, 'gms-local-key-manager:'.$purpose.':'.$keyName));
    }

    /**
     * @return non-empty-string
     */
    private static function nonEmpty(string $bytes): string
    {
        if ($bytes === '') {
            throw new RuntimeException('Key derivation produced no key.');
        }

        return $bytes;
    }
}
