<?php

namespace App\Actions\Citizen;

use App\Domain\Intake\DeskDisplayNotFound;
use App\Support\Crypto\DisplayCode;
use App\Support\Crypto\DisplaySeal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The citizen display of a walk-in desk, as the citizen site sees it (C14;
 * ADR-0030, proposed; issue #623; Q184), part c. A display enrols once with
 * its one-time code and the public half of a key pair its browser made and
 * keeps; it then holds a long random token in an HttpOnly cookie. Only the
 * SHA-256 of the token is stored. With the token it takes the receipt
 * sealed for it, once, and opens it itself: this site never can.
 */
final class CitizenDeskDisplay
{
    public const COOKIE = 'gms_desk_display';

    /**
     * Spends $code and keeps $publicKey (65 bytes, an uncompressed P-256
     * point). Null when no display waits for the code, or the key is not one.
     *
     * @return array{id: string, name: string, token: string}|null the token is for the cookie, and kept nowhere
     */
    public function enrol(#[\SensitiveParameter] string $code, string $publicKey): ?array
    {
        if (DisplayCode::normalise($code) === null || ! self::isPoint($publicKey)) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        try {
            DB::transaction(fn (): mixed => DB::scalar(
                "SELECT citizen.enrol_desk_display(decode(?, 'hex'), decode(?, 'hex'), decode(?, 'hex'))",
                [bin2hex(DisplayCode::hash($code)), bin2hex($publicKey), self::tokenHash($token)],
            ));
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['P0002', '22023'], true)) {
                return null;
            }
            throw $e;
        }

        $display = $this->find($token);

        return $display === null ? null : $display + ['token' => $token];
    }

    /**
     * The enrolled display that holds $token, marked as seen today; null for
     * no token, a malformed one, or one of a retired display.
     *
     * @return array{id: string, name: string}|null
     */
    public function find(#[\SensitiveParameter] ?string $token): ?array
    {
        if (! self::isToken($token)) {
            return null;
        }

        /** @var object{id: string, name: string}|null $row */
        $row = DB::transaction(fn (): ?object => DB::selectOne(
            "SELECT id, name FROM citizen.desk_display(decode(?, 'hex'))", [self::tokenHash((string) $token)],
        ));

        return $row === null ? null : ['id' => $row->id, 'name' => $row->name];
    }

    /**
     * The oldest receipt sealed for the display that holds $token, taken
     * once: it is wiped as it is handed over. Null when none waits.
     *
     * @return array{id: string, display_id: string, ephemeral_key: string, nonce: string, ciphertext: string, locale: string}|null raw bytes
     *
     * @throws DeskDisplayNotFound when $token is not an enrolled display's
     */
    public function take(#[\SensitiveParameter] ?string $token): ?array
    {
        if (! self::isToken($token)) {
            throw new DeskDisplayNotFound('Not an enrolled display.');
        }

        try {
            /** @var object{id: string, display_id: string, ephemeral_key: string, nonce: string, ciphertext: string, locale: string}|null $row */
            $row = DB::transaction(fn (): ?object => DB::selectOne(
                "SELECT id, display_id, encode(ephemeral_key, 'hex') AS ephemeral_key, encode(nonce, 'hex') AS nonce,
                        encode(ciphertext, 'hex') AS ciphertext, locale
                   FROM citizen.take_display_receipt(decode(?, 'hex'))",
                [self::tokenHash((string) $token)],
            ));
        } catch (QueryException $e) {
            throw $e->getCode() === '42501' ? new DeskDisplayNotFound('Not an enrolled display.', previous: $e) : $e;
        }

        if ($row === null) {
            return null;
        }

        return [
            'id' => $row->id,
            'display_id' => $row->display_id,
            'ephemeral_key' => self::bytes($row->ephemeral_key),
            'nonce' => self::bytes($row->nonce),
            'ciphertext' => self::bytes($row->ciphertext),
            'locale' => $row->locale,
        ];
    }

    private static function isPoint(string $publicKey): bool
    {
        if (strlen($publicKey) !== 65 || $publicKey[0] !== "\x04") {
            return false;
        }

        // A point that is not on the curve cannot be sealed to; refuse it now.
        return openssl_pkey_get_public(DisplaySeal::pem($publicKey)) !== false;
    }

    private static function isToken(?string $token): bool
    {
        return $token !== null && preg_match('/^[0-9a-f]{64}$/', $token) === 1;
    }

    private static function tokenHash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    private static function bytes(string $hex): string
    {
        $bytes = hex2bin($hex);
        if ($bytes === false) {
            throw new RuntimeException('The database gave bytes that are not hex.');
        }

        return $bytes;
    }
}
