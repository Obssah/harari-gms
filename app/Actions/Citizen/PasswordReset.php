<?php

namespace App\Actions\Citizen;

use App\Domain\Identity\InvalidAccountField;
use App\Domain\Messaging\ChannelPaused;
use App\Rules\CitizenPassword;
use App\Support\Auth\PasswordVerifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A forgotten password, reset with a code sent to the account's confirmed
 * email address (ADR-0046; issue #1127; threat model §14). There is no
 * reset by SMS until SMS is connected, and none for an account without a
 * confirmed address: its grievances stay reachable with each receipt code
 * and PIN.
 *
 * - start() answers the same for every phone number: a mail id. The
 *   account is named by its mobile number only, never by its address
 *   (ADR-0050; issue #1254). Only an account with a confirmed address gets
 *   a mail. Its limits (3 an
 *   hour, 10 a day for one address) refuse silently too.
 * - finish() is true only for the right code, within 15 minutes and 5
 *   tries. Then the new password is set, the wrong tries are cleared,
 *   every sign-in of the account ends, and a notice goes to the address.
 *
 * Nothing here logs the number, the address, the code or the password.
 */
final class PasswordReset
{
    public function __construct(
        private readonly AccountKeys $lookups,
        private readonly MailCodes $codes,
        private readonly PasswordVerifier $passwords,
        private readonly CitizenChannels $channels,
    ) {}

    /**
     * @param  string  $phone  the account's mobile number, as typed (09…, 9…, +2519…)
     * @return string the mail, to send back with the code, whether or not one was queued
     *
     * @throws InvalidArgumentException for an unknown language
     * @throws ChannelPaused while an administrator has paused email (D16)
     */
    public function start(#[\SensitiveParameter] string $phone, string $locale): string
    {
        if (! in_array($locale, PhoneSignIn::LOCALES, true)) {
            throw new InvalidArgumentException('Not a language of the site.');
        }
        $this->channels->assertEmailOpen();

        try {
            $lookup = $this->lookups->phone($phone);
        } catch (InvalidArgumentException) {
            // Not an Ethiopian mobile number (an email address too): no account answers, with the same work as for one.
            $lookup = '-';
        }
        $mail = $this->codes->make();

        DB::transaction(fn () => DB::select(
            'SELECT citizen.start_password_reset(?::uuid, ?, ?, ?, ?, ?, ?)',
            [$mail['id'], 'phone', $lookup, $locale, $mail['hash'], $mail['wrapped_dek'], $mail['code_enc']],
        ));

        return $mail['id'];
    }

    /**
     * @return bool true once the new password is set; false for a wrong code (the try counts) or one that can no longer be used
     *
     * @throws InvalidAccountField for a new password that cannot be used (nothing is tried)
     * @throws InvalidArgumentException for a code that is not 6 digits (not counted as a try)
     */
    public function finish(string $mailId, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $password): bool
    {
        $typed = MailCodes::typed($code);
        if ($typed === null) {
            throw new InvalidArgumentException('A code is 6 digits.');
        }
        if (CitizenPassword::problem($password) !== null) {
            throw new InvalidAccountField('password');
        }
        if (! Str::isUuid($mailId)) {
            return false;
        }

        $salt = $this->passwords->newSalt();

        return DB::transaction(fn () => DB::scalar(
            'SELECT citizen.reset_password(?::uuid, ?, ?, ?)',
            [$mailId, $this->codes->hash($mailId, $typed), $salt, $this->passwords->derive($password, $salt)],
        )) === true;
    }
}
