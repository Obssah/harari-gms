<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Citizen\CitizenFlags;
use App\Actions\Sms\ReceiveSms;
use App\Support\Messaging\InboundSmsGateway;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * POST /api/v1/sms/inbound (operation receiveSms; ADR-0036 point 2;
 * issue #1010): the SMS aggregator's webhook.
 *
 * - 404, as for a path that does not exist, while the D13 flag
 *   channel.sms_inbound is off or this deployment has no gateway.
 * - 413 for a body over gms.sms_inbound.max_body_bytes, unread.
 * - 401 without the aggregator's valid signature over the raw body.
 * - 400 for a signed body that is not one message.
 * - 204 otherwise. A message seen in the last 24 hours gets the same 204
 *   and is not handled again, so the aggregator stops retrying.
 *
 * The raw body is never written to a log or kept, and an answer never
 * repeats any of it. No session, cookie, CSRF token or proof-of-work: the
 * caller is the aggregator, not a browser. The edge lets only the
 * aggregators' published addresses reach this path.
 */
final class SmsInboundController
{
    public function __invoke(Request $request, InboundSmsGateway $gateways, CitizenFlags $flags, ReceiveSms $receive): Response
    {
        $gateway = $gateways->current();

        if ($gateway === null || ! $flags->on(CitizenFlags::SMS_INBOUND)) {
            abort(404);
        }

        $length = $request->headers->get('content-length');
        $limit = max(1, (int) config('gms.sms_inbound.max_body_bytes'));

        if ($length !== null && (int) $length > $limit) {
            return response()->noContent(413);
        }

        $body = $request->getContent();

        if (strlen($body) > $limit) {
            return response()->noContent(413);
        }

        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower($name)] = (string) ($values[0] ?? '');
        }

        if (! $gateway->authentic($body, $headers)) {
            return response()->noContent(401);
        }

        $message = $gateway->parse($body);

        if ($message === null) {
            return response()->noContent(400);
        }

        $receive->handle($gateway->provider(), $message);

        return response()->noContent();
    }
}
