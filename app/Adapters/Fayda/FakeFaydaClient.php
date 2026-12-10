<?php

namespace App\Adapters\Fayda;

use App\Ports\Fayda\FaydaException;
use App\Ports\Fayda\FaydaFlow;
use App\Ports\Fayda\FaydaIdentity;
use App\Ports\FaydaClient;

/**
 * Tests and staging only (architecture.md §4: in-memory fakes). Sends the
 * citizen straight back to the callback with a code; the code "fake:<sub>"
 * signs in that synthetic person. Refused in production
 * (App\Providers\PortServiceProvider).
 */
final class FakeFaydaClient implements FaydaClient
{
    public function isConfigured(): bool
    {
        return true;
    }

    public function authorizationUrl(FaydaFlow $flow, string $redirectUri, string $locale): string
    {
        return $redirectUri.'?'.http_build_query(['code' => 'fake:synthetic-person-1', 'state' => $flow->state]);
    }

    public function exchange(string $code, FaydaFlow $flow, string $redirectUri): FaydaIdentity
    {
        if (! str_starts_with($code, 'fake:') || strlen($code) <= 5) {
            throw new FaydaException('Not a code from the fake eSignet.');
        }

        return new FaydaIdentity(substr($code, 5), $flow->withName ? 'Synthetic Fayda Person' : null);
    }
}
