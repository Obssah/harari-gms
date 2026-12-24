<?php

namespace App\Actions\Citizen;

use App\Domain\Identity\MailCodeLimitReached;
use App\Domain\Identity\NotSignedIn;
use App\Domain\Messaging\ChannelPaused;
use App\Support\Crypto\FieldCipher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The email address of a citizen account, and the code that confirms it
 * (ADR-0046; issue #1127; threat model §14). An address opens nothing
 * until it is confirmed: no sign-in by it and no password reset.
 *
 * - show() gives the signed-in account its own address and whether it is
 *   confirmed.
 * - sendCode() queues a 6-digit code to that address: 15 minutes, 5 tries,
 *   3 codes an hour and 10 a day for one address.
 * - confirm() checks the code. The database compares and counts.
 *
 * Nothing here logs the address or the code.
 */
final class AccountEmail
{
    public const CONFIRMED = 'confirmed';

    public const WRONG = 'wrong';

    public const TAKEN = 'taken';

    public const ENDED = 'ended';

    private const CONTEXT = 'identity.citizen_accounts.email_enc';

    public function __construct(
        private readonly FieldCipher $fields,
        private readonly MailCodes $codes,
        private readonly CitizenChannels $channels,
    ) {}

    /**
     * @return array{email: string|null, confirmed: bool}
     *
     * @throws NotSignedIn with no live sign-in
     */
    public function show(#[\SensitiveParameter] ?string $token): array
    {
        $hash = AccountSessions::hash($token) ?? throw new NotSignedIn;

        /** @var list<object{email_enc: string|null, confirmed: bool}> $rows */
        $rows = DB::transaction(fn () => DB::select('SELECT * FROM citizen.account_email(?)', [$hash]));
        if ($rows === []) {
            throw new NotSignedIn;
        }

        return [
            'email' => $rows[0]->email_enc === null ? null : $this->fields->decrypt($rows[0]->email_enc, self::CONTEXT),
            'confirmed' => $rows[0]->confirmed === true,
        ];
    }

    /**
     * @return string|null the mail, to send back with the code; null when the account has no address to confirm
     *
     * @throws NotSignedIn with no live sign-in
     * @throws InvalidArgumentException for an unknown language
     * @throws ChannelPaused while an administrator has paused email (D16)
     * @throws MailCodeLimitReached past the limits for this address or the day's budget
     */
    public function sendCode(#[\SensitiveParameter] ?string $token, string $locale): ?string
    {
        $hash = AccountSessions::hash($token) ?? throw new NotSignedIn;
        if (! in_array($locale, PhoneSignIn::LOCALES, true)) {
            throw new InvalidArgumentException('Not a language of the site.');
        }
        $now = $this->show($token);
        if ($now['email'] === null || $now['confirmed']) {
            return null;
        }
        $this->channels->assertEmailOpen();
        $mail = $this->codes->make();

        try {
            $queued = DB::transaction(fn () => DB::scalar(
                'SELECT citizen.start_email_confirmation(?::uuid, ?, ?, ?, ?, ?)',
                [$mail['id'], $hash, $locale, $mail['hash'], $mail['wrapped_dek'], $mail['code_enc']],
            ));
        } catch (QueryException $e) {
            throw ($e->errorInfo[0] ?? null) === '54000' ? new MailCodeLimitReached('No new code now.', previous: $e) : $e;
        }

        return $queued === true ? $mail['id'] : null;
    }

    /**
     * @return string CONFIRMED, WRONG (the try counts), TAKEN (another account confirmed the address first) or ENDED (ask for a new code)
     *
     * @throws InvalidArgumentException for a code that is not 6 digits (not counted as a try)
     */
    public function confirm(#[\SensitiveParameter] ?string $token, string $mailId, #[\SensitiveParameter] string $code): string
    {
        $typed = MailCodes::typed($code);
        if ($typed === null) {
            throw new InvalidArgumentException('A code is 6 digits.');
        }
        $hash = AccountSessions::hash($token);
        if ($hash === null || ! Str::isUuid($mailId)) {
            return self::ENDED;
        }

        return (string) DB::transaction(fn () => DB::scalar(
            'SELECT citizen.confirm_account_email(?::uuid, ?, ?)',
            [$mailId, $this->codes->hash($mailId, $typed), $hash],
        ));
    }
}
