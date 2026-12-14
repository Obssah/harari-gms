<?php

namespace App\Actions\Citizen;

use App\Domain\Identity\AccountSession;
use App\Domain\Identity\FaydaSignInFailed;
use App\Domain\Identity\FaydaStart;
use App\Domain\Identity\FaydaUnavailable;
use App\Ports\Fayda\FaydaException;
use App\Ports\Fayda\FaydaFlow;
use App\Ports\Fayda\FaydaUnreachable;
use App\Ports\FaydaClient;
use App\Ports\KeyManager;
use App\Support\Crypto\FieldCipher;
use DateTimeImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sign-in with Fayda, part h (issue #386; port list §7; domain model §4.1;
 * DPIA §4.2; Q152).
 *
 * - start() makes a flow (state, nonce, PKCE verifier and the name choice)
 *   and seals it with the app key for 10 minutes. The app keeps the sealed
 *   flow and opens the eSignet address; nothing is stored on the server.
 * - finish() opens the flow, checks the state, exchanges the code (the
 *   client checks the tokens: TM-3.4) and signs in. The account is keyed by
 *   the pairwise sub's blind index only; the sub is kept P2-sealed, and the
 *   verified name only when the citizen asked to use it.
 * - When eSignet gives no answer, or its configuration cannot be used, the
 *   answer is FaydaUnavailable at once: the citizen signs in with their
 *   phone instead (ASVS V16.5.2; issue #840).
 * - The web site (issue #888; Q259) starts with $web: eSignet sends the
 *   citizen back to the site's own address, gms.fayda.web_redirect_uri.
 *   The flow remembers which address it was made for, and finish() uses
 *   that one, as eSignet requires.
 */
final class FaydaSignIn
{
    public const MINUTES = 10;

    public function __construct(
        private readonly FaydaClient $fayda,
        private readonly StringEncrypter $encrypter,
        private readonly KeyManager $keys,
        private readonly FieldCipher $fields,
        private readonly CitizenFlags $flags,
    ) {}

    /**
     * @throws FaydaUnavailable when Fayda is not set up on this site, or eSignet cannot be used now
     * @throws InvalidArgumentException for an unknown language
     */
    public function start(bool $withName, string $locale, bool $web = false): FaydaStart
    {
        if (! in_array($locale, PhoneSignIn::LOCALES, true)) {
            throw new InvalidArgumentException('Not a language of the site.');
        }
        $redirectUri = $this->redirectUri($web);
        $flow = FaydaFlow::start($withName);
        $expires = now()->addMinutes(self::MINUTES)->toDateTimeImmutable();
        try {
            $authorizationUrl = $this->fayda->authorizationUrl($flow, $redirectUri, $locale);
        } catch (FaydaException $e) {
            throw new FaydaUnavailable('eSignet cannot be used now.', previous: $e);
        }

        return new FaydaStart(
            $authorizationUrl,
            $this->encrypter->encryptString(json_encode([
                'state' => $flow->state,
                'nonce' => $flow->nonce,
                'verifier' => $flow->verifier,
                'with_name' => $flow->withName,
                'locale' => $locale,
                'web' => $web,
                'expires' => $expires->getTimestamp(),
            ], JSON_THROW_ON_ERROR)),
            $expires,
        );
    }

    /**
     * @throws FaydaUnavailable when Fayda is not set up on this site, or eSignet gives no answer
     * @throws FaydaSignInFailed for a bad or ended flow, a wrong state, or a refused code
     */
    public function finish(#[\SensitiveParameter] string $sealedFlow, #[\SensitiveParameter] string $code, string $state): AccountSession
    {
        [$flow, $locale, $web] = $this->open($sealedFlow);
        $redirectUri = $this->redirectUri($web);
        if (! $flow->matchesState($state)) {
            throw new FaydaSignInFailed('The sign-in does not match.');
        }

        try {
            $identity = $this->fayda->exchange($code, $flow, $redirectUri);
        } catch (FaydaUnreachable $e) {
            throw new FaydaUnavailable('eSignet gives no answer now.', previous: $e);
        } catch (FaydaException $e) {
            throw new FaydaSignInFailed('Fayda did not confirm the sign-in.', previous: $e);
        }

        $name = $flow->withName ? $identity->name : null;
        $token = AccountSessions::newToken();

        /** @var object{account_id: string, session_id: string, expires_at: string} $row */
        $row = DB::transaction(fn () => DB::selectOne(
            'SELECT * FROM citizen.sign_in_fayda(?, ?, ?, ?, ?)',
            [
                $this->keys->hmac('blind-index', 'fayda:'.$identity->sub),
                $this->fields->encrypt($identity->sub, 'identity.citizen_accounts.fayda_sub_enc'),
                $name === null ? null : $this->fields->encrypt($name, 'identity.citizen_accounts.display_name_enc'),
                $locale,
                AccountSessions::hash($token),
            ],
        ));

        return new AccountSession($row->account_id, $row->session_id, $token, new DateTimeImmutable($row->expires_at), 0);
    }

    /**
     * Whether Fayda sign-in can be offered: set up, with an address to come
     * back to, and turned on in D13 (citizen.fayda_sign_in; Q93; issue #965).
     */
    public function offered(bool $web = false): bool
    {
        $uri = config($web ? 'gms.fayda.web_redirect_uri' : 'gms.fayda.redirect_uri');

        return $this->fayda->isConfigured() && is_string($uri) && $uri !== '' && $this->flags->on(CitizenFlags::FAYDA_SIGN_IN);
    }

    private function redirectUri(bool $web): string
    {
        $uri = config($web ? 'gms.fayda.web_redirect_uri' : 'gms.fayda.redirect_uri');
        if (! $this->fayda->isConfigured() || ! is_string($uri) || $uri === '') {
            throw new FaydaUnavailable('Fayda sign-in is not set up.');
        }
        if (! $this->flags->on(CitizenFlags::FAYDA_SIGN_IN)) {
            throw new FaydaUnavailable('Fayda sign-in is turned off.');
        }

        return $uri;
    }

    /** @return array{0: FaydaFlow, 1: string, 2: bool} */
    private function open(#[\SensitiveParameter] string $sealedFlow): array
    {
        try {
            $data = json_decode($this->encrypter->decryptString($sealedFlow), true);
        } catch (DecryptException $e) {
            throw new FaydaSignInFailed('Not a sign-in from this site.', previous: $e);
        }
        if (! is_array($data) || ! is_string($data['state'] ?? null) || ! is_string($data['nonce'] ?? null)
            || ! is_string($data['verifier'] ?? null) || ! is_bool($data['with_name'] ?? null)
            || ! is_string($data['locale'] ?? null) || ! is_int($data['expires'] ?? null)) {
            throw new FaydaSignInFailed('Not a sign-in from this site.');
        }
        if ($data['expires'] <= now()->getTimestamp()) {
            throw new FaydaSignInFailed('The sign-in has ended.');
        }

        // A flow sealed before the web had its own address is the app's.
        $web = $data['web'] ?? false;
        if (! is_bool($web)) {
            throw new FaydaSignInFailed('Not a sign-in from this site.');
        }

        return [new FaydaFlow($data['state'], $data['nonce'], $data['verifier'], $data['with_name']), $data['locale'], $web];
    }
}
