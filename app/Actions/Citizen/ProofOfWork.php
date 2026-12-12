<?php

namespace App\Actions\Citizen;

use App\Ports\KeyManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use JsonException;

/**
 * Adaptive proof-of-work on the citizen API (issue #390; ADR-0014; Q154):
 * a self-hosted ALTCHA challenge, with no cookies and no third-party calls.
 *
 * A challenge is stateless. Its salt carries its expiry, and its signature
 * is an HMAC under the key manager's `proof-of-work` key, so the site keeps
 * nothing until a solution comes back. A solution is used once: the cache
 * remembers its challenge until the challenge ends.
 *
 * The check switches on per route under load, or when the edge says its
 * WAF flagged the client. The count is per route and carries nothing
 * about the client (architecture.md §4.1 rule 8).
 */
final class ProofOfWork
{
    public const ALGORITHM = 'SHA-256';

    public function __construct(private readonly KeyManager $keys) {}

    /**
     * A fresh challenge, in ALTCHA's shape.
     *
     * @return array{algorithm: string, challenge: string, maxnumber: int, salt: string, signature: string}
     */
    public function challenge(): array
    {
        $maxNumber = self::maxNumber();
        $salt = bin2hex(random_bytes(12)).'?expires='.now()->addMinutes((int) config('gms.proof_of_work.ttl_minutes'))->getTimestamp();
        $challenge = hash('sha256', $salt.random_int(0, $maxNumber));

        return [
            'algorithm' => self::ALGORITHM,
            'challenge' => $challenge,
            'maxnumber' => $maxNumber,
            'salt' => $salt,
            'signature' => $this->keys->hmac('proof-of-work', $challenge),
        ];
    }

    /**
     * Whether this request to the route must carry a solution. Every
     * request counts towards the route's minute, whatever the mode.
     */
    public function required(string $route, bool $edgeFlagged): bool
    {
        $count = RateLimiter::hit('proof-of-work:'.$route, 60);

        return match (config('gms.proof_of_work.mode')) {
            'off' => false,
            'adaptive' => $edgeFlagged || $count > (int) config('gms.proof_of_work.threshold_per_minute'),
            default => true,
        };
    }

    /**
     * Whether the ALTCHA payload (base64 JSON) solves a challenge this
     * site signed, before it ends, for the first time.
     */
    public function accept(?string $payload): bool
    {
        $solution = self::decode($payload);

        if ($solution === null) {
            return false;
        }

        ['challenge' => $challenge, 'number' => $number, 'salt' => $salt, 'signature' => $signature] = $solution;

        if (preg_match('/^[0-9a-f]{24}\?expires=([0-9]{1,12})$/', $salt, $match) !== 1) {
            return false;
        }

        $secondsLeft = (int) $match[1] - now()->getTimestamp();

        if ($secondsLeft <= 0
            || $number > self::maxNumber()
            || ! hash_equals(hash('sha256', $salt.$number), $challenge)
            || ! hash_equals($this->keys->hmac('proof-of-work', $challenge), $signature)) {
            return false;
        }

        return Cache::add('proof-of-work:used:'.$challenge, true, $secondsLeft);
    }

    /**
     * @return array{challenge: string, number: int, salt: string, signature: string}|null
     */
    private static function decode(?string $payload): ?array
    {
        $json = $payload === null ? false : base64_decode($payload, true);

        if ($json === false || $json === '') {
            return null;
        }

        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data)
            || ($data['algorithm'] ?? null) !== self::ALGORITHM
            || ! is_string($data['challenge'] ?? null)
            || ! is_int($data['number'] ?? null)
            || $data['number'] < 0
            || ! is_string($data['salt'] ?? null)
            || ! is_string($data['signature'] ?? null)) {
            return null;
        }

        return ['challenge' => $data['challenge'], 'number' => $data['number'], 'salt' => $data['salt'], 'signature' => $data['signature']];
    }

    private static function maxNumber(): int
    {
        return max(1, (int) config('gms.proof_of_work.maxnumber'));
    }
}
