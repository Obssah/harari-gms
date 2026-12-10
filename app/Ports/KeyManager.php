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
 * (identity vault names), contact-kek (identity vault contacts) and
 * evidence-kek (evidence objects).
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
}
