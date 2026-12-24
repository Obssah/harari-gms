<?php

namespace App\Actions\Citizen;

use App\Domain\Identity\AccountSession;
use App\Domain\Identity\OtpCodeEnded;
use App\Domain\Identity\OtpLimitReached;
use App\Domain\Intake\ContactAddress;
use App\Domain\Messaging\ChannelPaused;
use App\Ports\KeyManager;
use App\Support\Crypto\FieldCipher;
use App\Support\Crypto\VaultCipher;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Phone OTP sign-in for identified filers, part a (threat model §5.3
 * pathway 2; notifications.md §9; issue #370; Q145).
 *
 * - start() makes a 6-digit code, keeps only its keyed hash, bound to a
 *   new challenge, and seals the number and the code with contact-kek for
 *   the sender. The number also goes P2-encrypted, for the account.
 * - verify() checks a code against its challenge. A right code finds or
 *   makes the account and starts a session (#374); a wrong one returns null
 *   (the try counts).
 *
 * Keyed hashes use blind-index, with a prefix per use so a number's index
 * and a code's hash never meet. Nothing here logs the number or the code.
 */
final class PhoneSignIn
{
    public const LOCALES = ['har', 'om', 'am', 'en'];

    public function __construct(
        private readonly KeyManager $keys,
        private readonly FieldCipher $fields,
        private readonly VaultCipher $vault,
        private readonly CitizenChannels $channels,
    ) {}

    /**
     * The block a number belongs to (threat model TM-3.5; Q191): +251 and
     * the first three digits, about a million numbers. The hourly budget
     * of codes is counted per block.
     */
    public static function prefix(#[\SensitiveParameter] string $phone): string
    {
        return substr(ContactAddress::normalise('sms', $phone), 0, 7);
    }

    /** The number's blind index, as the account keeps it. */
    public function phoneLookup(#[\SensitiveParameter] string $phone): string
    {
        return $this->keys->hmac('blind-index', 'phone:'.ContactAddress::normalise('sms', $phone));
    }

    /**
     * @return string the challenge, to send back with the code
     *
     * @throws InvalidArgumentException for a number that is not an Ethiopian mobile, or an unknown language
     * @throws OtpLimitReached past the limits for this number, its block of numbers or the day's budget
     * @throws ChannelPaused while an administrator has paused SMS (D16; issue #1108)
     */
    public function start(#[\SensitiveParameter] string $phone, string $locale): string
    {
        $this->channels->assertSmsOpen();
        if (! in_array($locale, self::LOCALES, true)) {
            throw new InvalidArgumentException('Not a language of the site.');
        }
        $number = ContactAddress::normalise('sms', $phone);
        $challenge = (string) Str::uuid7();
        $code = sprintf('%06d', random_int(0, 999_999));

        $sealed = $this->vault->seal(['phone_enc' => $number, 'code_enc' => $code], VaultCipher::CONTACT_KEK, 'identity.otp_challenges');

        try {
            DB::transaction(fn () => DB::select(
                'SELECT citizen.start_phone_otp(?::uuid, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $challenge, $this->phoneLookup($number), self::prefix($number), $locale, $this->codeHash($challenge, $code),
                    $this->fields->encrypt($number, 'identity.citizen_accounts.phone_enc'),
                    $sealed['wrapped_dek'], $sealed['fields']['phone_enc'], $sealed['fields']['code_enc'],
                ],
            ));
        } catch (QueryException $e) {
            throw ($e->errorInfo[0] ?? null) === '54000' ? new OtpLimitReached('No new code now.', previous: $e) : $e;
        }

        return $challenge;
    }

    /**
     * @return AccountSession|null a new session, or null for a wrong code
     *
     * @throws InvalidArgumentException for a code that is not 6 digits (not counted as a try)
     * @throws OtpCodeEnded for an unknown challenge or a code that can no longer be used
     */
    public function verify(string $challengeId, #[\SensitiveParameter] string $code): ?AccountSession
    {
        $code = (string) preg_replace('/\s+/', '', $code);
        if (preg_match('/^\d{6}$/', $code) !== 1 || ! Str::isUuid($challengeId)) {
            throw new InvalidArgumentException('A code is 6 digits.');
        }

        $token = AccountSessions::newToken();
        try {
            /** @var list<object{account_id: string, session_id: string, expires_at: string, failed_tries: int}> $rows */
            $rows = DB::transaction(fn () => DB::select(
                'SELECT * FROM citizen.sign_in_phone_otp(?::uuid, ?, ?)',
                [$challengeId, $this->codeHash($challengeId, $code), AccountSessions::hash($token)],
            ));
        } catch (QueryException $e) {
            throw in_array($e->errorInfo[0] ?? null, ['P0002', '55000'], true)
                ? new OtpCodeEnded('Ask for a new code.', previous: $e)
                : $e;
        }

        return $rows === [] ? null : new AccountSession(
            $rows[0]->account_id,
            $rows[0]->session_id,
            $token,
            new DateTimeImmutable($rows[0]->expires_at),
            $rows[0]->failed_tries,
        );
    }

    private function codeHash(string $challengeId, #[\SensitiveParameter] string $code): string
    {
        return $this->keys->hmac('blind-index', 'otp:'.strtolower($challengeId).':'.$code);
    }
}
