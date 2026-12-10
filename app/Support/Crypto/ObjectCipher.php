<?php

namespace App\Support\Crypto;

use App\Domain\Evidence\EvidenceTampered;
use App\Ports\KeyManager;
use RuntimeException;

/**
 * Envelope encryption for evidence objects (ADR-0011, data-model.md §7):
 * AES-256-GCM with a fresh data key per object, wrapped by the key
 * manager's evidence-kek. The object key is the associated data, so an
 * object copied under another key does not decrypt.
 *
 * Object format: gev1 || 12-byte nonce || ciphertext || 16-byte tag.
 * Objects are encrypted whole, in memory, which is fine at the A12 limit
 * (5 MB); larger, streamed uploads will need a chunked format (gev2).
 */
final class ObjectCipher
{
    public const KEK = 'evidence-kek';

    private const VERSION = 'gev1';

    public function __construct(private readonly KeyManager $keys) {}

    /**
     * @return array{ciphertext: string, wrapped_dek: string}
     */
    public function encrypt(#[\SensitiveParameter] string $plaintext, string $objectKey): array
    {
        $dataKey = random_bytes(32);
        $nonce = random_bytes(12);
        $tag = '';

        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $dataKey, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($objectKey), 16);

        if ($ciphertext === false) {
            throw new RuntimeException('Evidence encryption failed.');
        }

        $wrapped = $this->keys->wrap(self::KEK, $dataKey);
        sodium_memzero($dataKey);

        return ['ciphertext' => self::VERSION.$nonce.$ciphertext.$tag, 'wrapped_dek' => $wrapped];
    }

    /**
     * @throws EvidenceTampered
     */
    public function decrypt(string $object, string $wrappedDek, string $objectKey): string
    {
        if (strlen($object) < 4 + 12 + 16 || ! str_starts_with($object, self::VERSION)) {
            throw new EvidenceTampered('Not an evidence object.');
        }

        try {
            $dataKey = $this->keys->unwrap(self::KEK, $wrappedDek);
        } catch (RuntimeException $e) {
            throw new EvidenceTampered('The data key does not unwrap.', previous: $e);
        }

        $nonce = substr($object, 4, 12);
        $tag = substr($object, -16);
        $ciphertext = substr($object, 16, -16);

        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $dataKey, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($objectKey));
        sodium_memzero($dataKey);

        if ($plaintext === false) {
            throw new EvidenceTampered('The object does not decrypt.');
        }

        return $plaintext;
    }

    private static function aad(string $objectKey): string
    {
        return self::VERSION.'|'.$objectKey;
    }
}
