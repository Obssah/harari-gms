<?php

namespace App\Support\Crypto;

use App\Ports\KeyManager;
use RuntimeException;

/**
 * P2 field encryption (data-model.md §7): AES-256-GCM in the application,
 * with a fresh data key per value, wrapped by the key manager's p2-kek.
 *
 * The context (table and column) is the associated data, so a ciphertext
 * copied into another column or table does not decrypt.
 *
 * Format: p2v1.<wrapped data key>.<nonce>.<ciphertext>.<tag>, each part
 * base64url without padding.
 */
final class FieldCipher
{
    private const VERSION = 'p2v1';

    private const KEK = 'p2-kek';

    public function __construct(private readonly KeyManager $keys) {}

    public function encrypt(#[\SensitiveParameter] string $plaintext, string $context): string
    {
        $dataKey = random_bytes(32);
        $nonce = random_bytes(12);
        $tag = '';

        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $dataKey, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($context), 16);

        if ($ciphertext === false) {
            throw new RuntimeException('P2 encryption failed.');
        }

        $wrapped = $this->keys->wrap(self::KEK, $dataKey);
        sodium_memzero($dataKey);

        return implode('.', [self::VERSION, ...array_map(self::b64(...), [$wrapped, $nonce, $ciphertext, $tag])]);
    }

    public function decrypt(string $envelope, string $context): string
    {
        $parts = explode('.', $envelope);

        if (count($parts) !== 5 || $parts[0] !== self::VERSION) {
            throw new RuntimeException('Not a P2 value.');
        }

        [$wrapped, $nonce, $ciphertext, $tag] = array_map(self::unb64(...), array_slice($parts, 1));
        $dataKey = $this->keys->unwrap(self::KEK, $wrapped);

        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $dataKey, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($context));
        sodium_memzero($dataKey);

        if ($plaintext === false) {
            throw new RuntimeException('The P2 value does not decrypt in context '.$context.'.');
        }

        return $plaintext;
    }

    private static function aad(string $context): string
    {
        return self::VERSION.'|'.$context;
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function unb64(string $text): string
    {
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        if ($bytes === false) {
            throw new RuntimeException('Not a P2 value.');
        }

        return $bytes;
    }
}
