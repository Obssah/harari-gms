<?php

namespace App\Actions\Citizen;

use App\Domain\Identity\InvalidAccountField;
use App\Domain\Identity\NotSignedIn;
use App\Domain\Intake\ContactAddress;
use App\Support\Crypto\FieldCipher;
use App\Support\Crypto\VaultCipher;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Another email address for the signed-in citizen's account, or none
 * (ADR-0046; issue #1139; threat model §20).
 *
 * - The current password is asked, and compared by the database as at
 *   sign-in: a wrong one counts, and every 5th pauses the account for 15
 *   minutes. An account with no password has none to ask for.
 * - A new address is not confirmed: it opens nothing until its own code
 *   is typed (AccountEmail). Whether another account has the address is
 *   not said here; that shows only when the code is typed.
 * - Without an address, a forgotten password cannot be reset.
 *
 * Nothing here logs the address or the password.
 */
final class AccountEmailChange
{
    public const SET = 'set';

    public const REMOVED = 'removed';

    public const SAME = 'same';

    public const LIMIT = 'limit';

    public const WRONG = 'wrong';

    public const PAUSED = 'paused';

    public const ENDED = 'ended';

    public function __construct(
        private readonly AccountKeys $lookups,
        private readonly FieldCipher $fields,
        private readonly VaultCipher $vault,
        private readonly AccountPassword $passwords,
    ) {}

    /**
     * @param  string|null  $email  the new address; null to remove the address
     * @return string SET (not confirmed yet), REMOVED, SAME (nothing changed), LIMIT (too many new addresses today), WRONG (the try counts, unless nothing was typed), PAUSED or ENDED (no live sign-in)
     *
     * @throws InvalidAccountField for an address that cannot be used (nothing is tried)
     */
    public function change(
        #[\SensitiveParameter] ?string $token,
        #[\SensitiveParameter] ?string $current,
        #[\SensitiveParameter] ?string $email,
    ): string {
        $address = null;
        if ($email !== null) {
            try {
                $address = ContactAddress::normalise('email', $email);
            } catch (InvalidArgumentException) {
                throw new InvalidAccountField('email');
            }
        }
        $hash = AccountSessions::hash($token);
        if ($hash === null) {
            return self::ENDED;
        }

        try {
            $typed = $this->passwords->current($hash, $current);
        } catch (NotSignedIn) {
            return self::ENDED;
        }
        if ($typed['asked'] && ! is_string($typed['verifier'])) {
            return self::WRONG;
        }
        $sealed = $address === null
            ? ['wrapped_dek' => null, 'fields' => ['email_sealed' => null]]
            : $this->vault->seal(['email_sealed' => $address], VaultCipher::CONTACT_KEK, 'identity.citizen_accounts');

        return (string) DB::transaction(fn () => DB::scalar(
            'SELECT citizen.set_account_email(?, ?, ?, ?, ?, ?)',
            [
                $hash,
                $typed['verifier'],
                $address === null ? null : $this->lookups->email($address),
                $address === null ? null : $this->fields->encrypt($address, 'identity.citizen_accounts.email_enc'),
                $sealed['wrapped_dek'],
                $sealed['fields']['email_sealed'],
            ],
        ));
    }
}
