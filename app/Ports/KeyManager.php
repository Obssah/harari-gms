<?php

namespace App\Ports;

/**
 * The key manager (architecture.md §4 and §7, data-model.md §7).
 *
 * Keys never leave the key manager: callers hand it data and a key name,
 * and get back a wrapped key or a MAC. Production uses OpenBao Transit;
 * development and tests use the local adapter.
 *
 * Key names in use (threat-model.md §7.2): p2-kek (P2 field encryption),
 * receipt-pepper (receipt lookup, threat model §6.1 control 2), vault-kek
 * (identity vault names), contact-kek (identity vault contacts),
 * evidence-kek (evidence objects), audit-anchor (Ed25519 signing of the
 * daily audit anchor, data-model.md §8) and blind-index (citizen phone and
 * OTP lookups, with a prefix per use; issue #370).
 */
interface KeyManager
{
    /**
     * Wrap (encrypt) a data key with the named key-encryption key. The
     * result is opaque and names the key version, so keys can rotate.
     */
    public function wrap(string $keyName, #[\SensitiveParameter] string $dataKey): string;

    /**
     * Unwrap a value made by wrap() with the same key name.
     *
     * @throws \RuntimeException when the value was not made by this key
     */
    public function unwrap(string $keyName, string $wrapped): string;

    /**
     * Keyed MAC of the data (blind indexes, receipt lookup). The result
     * names the key version.
     */
    public function hmac(string $keyName, #[\SensitiveParameter] string $data): string;

    /**
     * Ed25519 signature of the data with the named signing key. The result
     * names the key version.
     */
    public function sign(string $keyName, string $data): string;

    /**
     * Whether the signature was made by sign() over this data with this key.
     */
    public function verify(string $keyName, string $data, string $signature): bool;

    /**
     * The named signing key's current public key, base64, so a verifier
     * outside the system can check signatures without the key manager.
     */
    public function publicKey(string $keyName): string;
}
