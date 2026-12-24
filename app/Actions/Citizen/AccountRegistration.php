<?php

namespace App\Actions\Citizen;

use App\Domain\Identity\AccountLimitReached;
use App\Domain\Identity\AccountSession;
use App\Domain\Identity\InvalidAccountField;
use App\Domain\Intake\ContactAddress;
use App\Rules\CitizenPassword;
use App\Support\Auth\PasswordVerifier;
use App\Support\Crypto\FieldCipher;
use App\Support\Crypto\VaultCipher;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A new citizen account with a name, a phone number and a password, and an
 * email address if the citizen gives one (ADR-0046; issue #1118; Q302).
 *
 * - No SMS code is asked: SMS is not connected. The number is kept as "not
 *   proved" until its holder signs in with a code, which takes the
 *   account back (citizen.verify_phone_otp).
 * - The name and the number are P2, sealed here. The address is kept
 *   twice: P2 for the account page, and sealed with contact-kek for the
 *   sender. It is not confirmed here and opens nothing until it is.
 * - The database gets only the password's verifier (PasswordVerifier).
 *
 * Nothing here logs the name, the number, the address or the password.
 */
final class AccountRegistration
{
    /** The longest name, as on the account page and the API. */
    public const NAME_MAX = 100;

    public function __construct(
        private readonly AccountKeys $lookups,
        private readonly FieldCipher $fields,
        private readonly VaultCipher $vault,
        private readonly PasswordVerifier $passwords,
    ) {}

    /**
     * @return AccountSession|null the account's first sign-in, or null when the number already has an account
     *
     * @throws InvalidAccountField for a name, number, address, password or language that cannot be used
     * @throws AccountLimitReached once the day's budget of new accounts is spent
     */
    public function register(
        #[\SensitiveParameter] string $name,
        #[\SensitiveParameter] string $phone,
        #[\SensitiveParameter] ?string $email,
        #[\SensitiveParameter] string $password,
        string $locale,
    ): ?AccountSession {
        if (! in_array($locale, PhoneSignIn::LOCALES, true)) {
            throw new InvalidAccountField('locale');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX || preg_match('/^[^\p{C}]+$/u', $name) !== 1) {
            throw new InvalidAccountField('name');
        }
        try {
            $number = ContactAddress::normalise('sms', $phone);
        } catch (InvalidArgumentException) {
            throw new InvalidAccountField('phone');
        }
        $address = null;
        if ($email !== null && trim($email) !== '') {
            try {
                $address = ContactAddress::normalise('email', $email);
            } catch (InvalidArgumentException) {
                throw new InvalidAccountField('email');
            }
        }
        if (CitizenPassword::problem($password) !== null) {
            throw new InvalidAccountField('password');
        }

        $salt = $this->passwords->newSalt();
        $sealed = $address === null
            ? ['wrapped_dek' => null, 'fields' => ['email_sealed' => null]]
            : $this->vault->seal(['email_sealed' => $address], VaultCipher::CONTACT_KEK, 'identity.citizen_accounts');
        $token = AccountSessions::newToken();

        try {
            /** @var list<object{account_id: string, session_id: string, expires_at: string}> $rows */
            $rows = DB::transaction(fn () => DB::select(
                'SELECT * FROM citizen.register_account(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $this->lookups->phone($number),
                    $this->fields->encrypt($number, 'identity.citizen_accounts.phone_enc'),
                    $this->fields->encrypt($name, 'identity.citizen_accounts.display_name_enc'),
                    $locale,
                    $salt,
                    $this->passwords->derive($password, $salt),
                    $address === null ? null : $this->lookups->email($address),
                    $address === null ? null : $this->fields->encrypt($address, 'identity.citizen_accounts.email_enc'),
                    $sealed['wrapped_dek'],
                    $sealed['fields']['email_sealed'],
                    AccountSessions::hash($token),
                ],
            ));
        } catch (QueryException $e) {
            throw ($e->errorInfo[0] ?? null) === '54000' ? new AccountLimitReached('No new account now.', previous: $e) : $e;
        }

        return $rows === [] ? null : new AccountSession(
            $rows[0]->account_id,
            $rows[0]->session_id,
            $token,
            new DateTimeImmutable($rows[0]->expires_at),
            0,
        );
    }
}
