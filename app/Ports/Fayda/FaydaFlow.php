<?php

namespace App\Ports\Fayda;

use Illuminate\Support\Str;

/**
 * One sign-in: state, nonce and PKCE verifier, kept in the session between
 * the redirect and the callback, and whether the citizen asked to use their
 * verified name.
 */
final readonly class FaydaFlow
{
    public function __construct(
        public string $state,
        public string $nonce,
        public string $verifier,
        public bool $withName,
    ) {}

    public static function start(bool $withName): self
    {
        return new self(Str::random(40), Str::random(40), Str::random(64), $withName);
    }

    /** RFC 7636 S256 code challenge. */
    public function challenge(): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '=');
    }

    /** Whether a callback's state belongs to this flow (constant time). */
    public function matchesState(string $state): bool
    {
        return hash_equals($this->state, $state);
    }
}
