<?php

namespace App\Adapters\SmsGateway;

use App\Domain\Sms\InboundSms;
use App\Ports\SmsGateway;
use JsonException;

/**
 * Tests and staging only, never in production (ADR-0036 part a). The body
 * is JSON {"id", "from", "text"}; the header X-Gms-Signature carries
 * "sha256=" and the HMAC-SHA256 of the raw body under the shared secret.
 * Staging sends synthetic numbers only.
 */
final class FakeSmsGateway implements SmsGateway
{
    public const HEADER = 'x-gms-signature';

    public function __construct(#[\SensitiveParameter] private readonly string $secret) {}

    public function provider(): string
    {
        return 'fake';
    }

    public function authentic(string $body, array $headers): bool
    {
        $given = $headers[self::HEADER] ?? '';

        return $this->secret !== '' && hash_equals(self::sign($body, $this->secret), $given);
    }

    public function parse(string $body): ?InboundSms
    {
        try {
            $data = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data)) {
            return null;
        }

        $id = $data['id'] ?? null;
        $from = $data['from'] ?? null;
        $text = $data['text'] ?? null;

        if (! is_string($id) || preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $id) !== 1
            || ! is_string($from) || preg_match('/^\+?[0-9]{6,15}$/', $from) !== 1
            || ! is_string($text) || ! mb_check_encoding($text, 'UTF-8')) {
            return null;
        }

        return new InboundSms($id, $from, $text);
    }

    /**
     * The header value the fake aggregator sends with a body.
     */
    public static function sign(string $body, #[\SensitiveParameter] string $secret): string
    {
        return 'sha256='.hash_hmac('sha256', $body, $secret);
    }
}
