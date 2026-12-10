<?php

namespace App\Audit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

/**
 * What a daily anchor signs (data-model.md §8): the system, the key, the
 * last event covered and its hash, the previous anchor, and the time. The
 * canonical text is compact JSON with the keys in this order; the
 * signature is over exactly those bytes, which are stored and exported as
 * they are, so a verifier never has to rebuild them.
 */
final readonly class AnchorStatement
{
    public const SYSTEM = 'harari-gms';

    public const KEY = 'audit-anchor';

    public function __construct(
        public int $upToEventId,
        public string $hashHex,
        public ?int $previousUpTo,
        public DateTimeImmutable $issuedAt,
        public string $keyFingerprint,
    ) {
        if ($upToEventId < 1 || preg_match('/^[0-9a-f]{64}$/', $hashHex) !== 1) {
            throw new InvalidArgumentException('An anchor names an event and its SHA-256 hash.');
        }
    }

    /**
     * The first 16 hex characters of the SHA-256 of the public key, so a
     * reader can tell which key signed without trusting the file for it.
     */
    public static function fingerprint(string $publicKeyBase64): string
    {
        return substr(hash('sha256', (string) base64_decode($publicKeyBase64, true)), 0, 16);
    }

    public function canonical(): string
    {
        return (string) json_encode([
            'system' => self::SYSTEM,
            'key' => self::KEY,
            'key_fingerprint' => $this->keyFingerprint,
            'up_to_event_id' => $this->upToEventId,
            'hash' => $this->hashHex,
            'previous_up_to' => $this->previousUpTo,
            'issued_at' => $this->issuedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Reads a statement back, refusing anything that is not exactly the
     * canonical text of its own fields.
     *
     * @throws InvalidArgumentException
     */
    public static function parse(string $canonical): self
    {
        try {
            $f = json_decode($canonical, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Not an anchor statement.', previous: $e);
        }

        if (! is_array($f) || ($f['system'] ?? null) !== self::SYSTEM || ($f['key'] ?? null) !== self::KEY
            || ! is_int($f['up_to_event_id'] ?? null) || ! is_string($f['hash'] ?? null)
            || ! is_string($f['key_fingerprint'] ?? null) || ! is_string($f['issued_at'] ?? null)
            || ! array_key_exists('previous_up_to', $f) || ! (is_int($f['previous_up_to']) || $f['previous_up_to'] === null)) {
            throw new InvalidArgumentException('Not an anchor statement.');
        }

        $issued = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $f['issued_at'], new DateTimeZone('UTC'));

        if ($issued === false) {
            throw new InvalidArgumentException('Not an anchor statement.');
        }

        $statement = new self($f['up_to_event_id'], $f['hash'], $f['previous_up_to'], $issued, $f['key_fingerprint']);

        if ($statement->canonical() !== $canonical) {
            throw new InvalidArgumentException('The statement is not in its canonical form.');
        }

        return $statement;
    }
}
