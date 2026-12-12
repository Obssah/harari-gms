<?php

namespace App\Actions\Citizen;

use App\Domain\Identity\NotSignedIn;
use App\Support\Crypto\FieldCipher;
use Illuminate\Support\Facades\DB;

/**
 * The name on a citizen account (issue #384; DPIA §4.2; Q151). The name is
 * P2: it is sealed here and the database keeps only the sealed text. The
 * assigned officer sees it with the filer's number (Q150).
 */
final class AccountName
{
    private const CONTEXT = 'identity.citizen_accounts.display_name_enc';

    public function __construct(private readonly FieldCipher $fields) {}

    /**
     * The account's name, or null for none.
     *
     * @throws NotSignedIn with no live session
     */
    public function show(#[\SensitiveParameter] ?string $token): ?string
    {
        $hash = AccountSessions::hash($token) ?? throw new NotSignedIn;

        /** @var list<object{display_name_enc: string|null}> $rows */
        $rows = DB::transaction(fn () => DB::select('SELECT * FROM citizen.account_name(?)', [$hash]));
        if ($rows === []) {
            throw new NotSignedIn;
        }

        return $rows[0]->display_name_enc === null ? null : $this->fields->decrypt($rows[0]->display_name_enc, self::CONTEXT);
    }

    /**
     * Sets the name, or clears it with null.
     *
     * @throws NotSignedIn with no live session
     */
    public function set(#[\SensitiveParameter] ?string $token, #[\SensitiveParameter] ?string $name): void
    {
        $hash = AccountSessions::hash($token) ?? throw new NotSignedIn;
        $sealed = $name === null ? null : $this->fields->encrypt($name, self::CONTEXT);

        if (DB::transaction(fn () => DB::scalar('SELECT citizen.set_account_name(?, ?)', [$hash, $sealed])) !== true) {
            throw new NotSignedIn;
        }
    }
}
