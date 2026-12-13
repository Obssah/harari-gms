<?php

namespace App\Support\Crypto;

use RuntimeException;

/**
 * Seals a desk filing's receipt to one citizen display's public key
 * (C14; ADR-0030, proposed; #623). The staff site can seal and never open:
 * only the display holds the private key, in its own browser.
 *
 * - ECDH on P-256 between a fresh key pair, used for this receipt only,
 *   and the display's public key (65 bytes, uncompressed).
 * - HKDF-SHA256 over the shared secret. The salt is the one-time public
 *   key; the info is "gms-desk-receipt-v1|<display id>|<receipt id>".
 * - AES-256-GCM with a fresh 12-byte nonce. The receipt's id is the
 *   associated data, and the 16-byte tag is appended to the ciphertext,
 *   as WebCrypto expects.
 */
final class DisplaySeal
{
    public const INFO = 'gms-desk-receipt-v1';

    /** The DER header of a P-256 SubjectPublicKeyInfo, before the 65-byte point. */
    private const SPKI_P256 = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** @return array{ephemeral_key: string, nonce: string, ciphertext: string} raw bytes */
    public function seal(string $displayPublicKey, string $displayId, string $receiptId, #[\SensitiveParameter] string $receipt): array
    {
        $peer = openssl_pkey_get_public(self::pem($displayPublicKey));
        if ($peer === false) {
            throw new RuntimeException('Not a display public key.');
        }

        $ephemeral = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($ephemeral === false) {
            throw new RuntimeException('No one-time key pair.');
        }

        $secret = openssl_pkey_derive($peer, $ephemeral, 32);
        if ($secret === false) {
            throw new RuntimeException('The key agreement failed.');
        }

        $ephemeralKey = self::point($ephemeral);
        $key = hash_hkdf('sha256', $secret, 32, self::info($displayId, $receiptId), $ephemeralKey);
        sodium_memzero($secret);

        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($receipt, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $receiptId, 16);
        sodium_memzero($key);

        if ($ciphertext === false) {
            throw new RuntimeException('Sealing failed.');
        }

        return ['ephemeral_key' => $ephemeralKey, 'nonce' => $nonce, 'ciphertext' => $ciphertext.$tag];
    }

    public static function info(string $displayId, string $receiptId): string
    {
        return self::INFO.'|'.$displayId.'|'.$receiptId;
    }

    /** A 65-byte uncompressed P-256 point as a PEM public key. */
    public static function pem(string $point): string
    {
        if (strlen($point) !== 65 || $point[0] !== "\x04") {
            throw new RuntimeException('Not an uncompressed P-256 point.');
        }

        return "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode((string) hex2bin(self::SPKI_P256).$point), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
    }

    /** The uncompressed point of an EC key. */
    public static function point(\OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);
        if ($details === false || ! isset($details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('Not an EC key.');
        }

        return "\x04".str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
    }
}
