<?php

namespace App\Ports;

use App\Domain\Sms\InboundSms;

/**
 * The aggregator in front of the short code, for messages coming in
 * (ADR-0036 point 1; integrations §2.8). Each aggregator signs its webhook
 * and shapes its body its own way; this interface hides both, so the
 * aggregator can change without code changes. No real adapter exists until
 * the aggregator is chosen (Q13, Q13a).
 */
interface SmsGateway
{
    /**
     * The aggregator's name, for the replay record: lower case, digits and
     * underscores, at most 40 characters.
     */
    public function provider(): string;

    /**
     * Whether the request carries the aggregator's valid signature over
     * the raw body. A missing or wrong signature is false, never an
     * exception.
     *
     * @param  array<string, string>  $headers  lower-case header names
     */
    public function authentic(string $body, array $headers): bool;

    /**
     * The message in an authentic body, or null when the body is not one
     * message in the aggregator's shape.
     */
    public function parse(string $body): ?InboundSms;
}
