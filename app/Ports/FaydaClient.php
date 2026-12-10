<?php

namespace App\Ports;

use App\Ports\Fayda\FaydaFlow;
use App\Ports\Fayda\FaydaIdentity;

/**
 * Sign-in with Fayda through the National ID Program's eSignet
 * (architecture.md §4, port p8; DPIA §4.2). Citizen site only, and only
 * for identified filing, after a consent screen.
 *
 * Claims (DPIA §4.2): the pairwise sub always; the name only when the
 * citizen ticks "use my verified name". Nothing else is requested or kept.
 */
interface FaydaClient
{
    public function isConfigured(): bool;

    /** The eSignet address to send the citizen to. */
    public function authorizationUrl(FaydaFlow $flow, string $redirectUri, string $locale): string;

    /**
     * Exchanges the code from the callback for the citizen's identity.
     * The caller has already checked the callback's state against the flow.
     *
     * @throws Fayda\FaydaException
     */
    public function exchange(string $code, FaydaFlow $flow, string $redirectUri): FaydaIdentity;
}
