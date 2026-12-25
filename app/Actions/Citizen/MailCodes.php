<?php

namespace App\Actions\Citizen;

use App\Ports\KeyManager;
use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Str;

/**
 * The six-digit codes sent to a citizen account's email address (ADR-0046;
 * issue #1127): one to confirm the address, one to reset a forgotten
 * password. The database keeps a code's keyed hash, bound to its mail;
 * the code itself is sealed with contact-kek for the sender and wiped once
 * sent, used or tried out. The hash has its own prefix under blind-index,
 * so it never meets a phone code's or an account's index.
 *
 * Nothing here logs or returns a code.
 */
final class MailCodes
{
    public const TABLE = 'identity.account_mails';

    /** How long a code may be typed (seconds), as the database says. */
    public const SECONDS = 900;

    public function __construct(
        private readonly KeyManager $keys,
        private readonly VaultCipher $vault,
    ) {}

    /**
     * A new mail id and its code, hashed and sealed.
     *
     * @return array{id: string, hash: string, wrapped_dek: string, code_enc: string}
     */
    public function make(): array
    {
        $id = (string) Str::uuid7();
        $code = sprintf('%06d', random_int(0, 999_999));
        $sealed = $this->vault->seal(['code_enc' => $code], VaultCipher::CONTACT_KEK, self::TABLE);

        return [
            'id' => $id,
            'hash' => $this->hash($id, $code),
            'wrapped_dek' => $sealed['wrapped_dek'],
            'code_enc' => (string) $sealed['fields']['code_enc'],
        ];
    }

    public function hash(string $mailId, #[\SensitiveParameter] string $code): string
    {
        return $this->keys->hmac('blind-index', 'mail:'.strtolower($mailId).':'.$code);
    }

    /** The code as typed, without spaces: 6 digits, or null for anything else. */
    public static function typed(#[\SensitiveParameter] string $code): ?string
    {
        $code = (string) preg_replace('/\s+/', '', $code);

        return preg_match('/^\d{6}$/', $code) === 1 ? $code : null;
    }
}
