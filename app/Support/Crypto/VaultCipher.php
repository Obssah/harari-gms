<?php

namespace App\Support\Crypto;

use App\Ports\KeyManager;
use RuntimeException;

/**
 * P3 encryption for the identity vault (data-model.md §7): one data key
 * per row, wrapped by the named key-encryption key (vault-kek for names,
 * contact-kek for contacts), and AES-256-GCM per field with the table and
 * field as associated data. The wrapped key is stored once, in the row's
 * wrapped_dek column, not inside each value.
 *
 * Field format: v1.<nonce>.<ciphertext>.<tag>, base64url without padding.
 *
 * The citizen site only seals; the key manager lets it wrap with these
 * keys but not unwrap. Opening a vault entry is the staff site's unseal
 * service (vault-kek) or the notification sender (contact-kek).
 */
final class VaultCipher
{
    public const VAULT_KEK = 'vault-kek';

    public const CONTACT_KEK = 'contact-kek';

    /** The number of a call-back by text: the citizen site wraps, the staff site opens it to call (ADR-0036 part c2; Q293). */
    public const CALLBACK_KEK = 'callback-kek';

    private const VERSION = 'v1';

    public function __construct(private readonly KeyManager $keys) {}

    /**
     * @param  array<string, string|null>  $fields  column => plaintext (null stays null)
     * @return array{wrapped_dek: string, fields: array<string, string|null>}
     */
    public function seal(#[\SensitiveParameter] array $fields, string $kek, string $table): array
    {
        $dataKey = random_bytes(32);
        $sealed = [];

        foreach ($fields as $column => $plaintext) {
            if ($plaintext === null) {
                $sealed[$column] = null;

                continue;
            }

            $nonce = random_bytes(12);
            $tag = '';
            $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $dataKey, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($table, $column), 16);

            if ($ciphertext === false) {
                throw new RuntimeException('Vault encryption failed.');
            }

            $sealed[$column] = implode('.', [self::VERSION, self::b64($nonce), self::b64($ciphertext), self::b64($tag)]);
        }

        $wrapped = $this->keys->wrap($kek, $dataKey);
        sodium_memzero($dataKey);

        return ['wrapped_dek' => $wrapped, 'fields' => $sealed];
    }

    /**
     * @param  array<string, string|null>  $fields  column => sealed value
     * @return array<string, string|null> column => plaintext
     */
    public function open(string $wrappedDek, array $fields, string $kek, string $table): array
    {
        $dataKey = $this->keys->unwrap($kek, $wrappedDek);
        $opened = [];

        try {
            foreach ($fields as $column => $value) {
                $opened[$column] = $value === null ? null : $this->openOne($value, $dataKey, $table, $column);
            }
        } finally {
            sodium_memzero($dataKey);
        }

        return $opened;
    }

    private function openOne(string $value, string $dataKey, string $table, string $column): string
    {
        $parts = explode('.', $value);

        if (count($parts) !== 4 || $parts[0] !== self::VERSION) {
            throw new RuntimeException('Not a vault value.');
        }

        [$nonce, $ciphertext, $tag] = array_map(self::unb64(...), array_slice($parts, 1));
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $dataKey, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($table, $column));

        if ($plaintext === false) {
            throw new RuntimeException("The vault value does not open as {$table}.{$column}.");
        }

        return $plaintext;
    }

    private static function aad(string $table, string $column): string
    {
        return self::VERSION.'|'.$table.'|'.$column;
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function unb64(string $text): string
    {
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        if ($bytes === false) {
            throw new RuntimeException('Not a vault value.');
        }

        return $bytes;
    }
}
