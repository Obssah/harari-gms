<?php

namespace App\Support\Messaging;

use App\Domain\Intake\ContactAddress;
use App\Ports\KeyManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The numbers that replied STOP (ADR-0036 point 3; notifications.md §4;
 * part b3; Q291). A number is kept only as an HMAC under the key manager's
 * `sms-stop` key, which the citizen site and the sender hold; both hash the
 * number in its normal form (+2519…), so a number written either way
 * matches.
 */
final class SmsStopList
{
    public function __construct(private readonly KeyManager $keys) {}

    /**
     * The keyed hash of an Ethiopian mobile number, or null for any other
     * number, which no case's SMS contact can be.
     */
    public function hash(#[\SensitiveParameter] string $number): ?string
    {
        try {
            return $this->keys->hmac('sms-stop', ContactAddress::normalise('sms', $number));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Records a STOP from $number (the citizen site, as gms_citizen).
     */
    public function stop(#[\SensitiveParameter] string $number): void
    {
        $hash = $this->hash($number);
        if ($hash !== null) {
            DB::transaction(fn () => DB::select('SELECT citizen.stop_sms(?)', [$hash]));
        }
    }

    /**
     * Whether $number stopped after the case's notice choices were last set
     * (the sender, as gms_worker). If so, SMS comes off the case's choices,
     * so the next claim cancels its SMS notices.
     */
    public function applies(string $caseId, #[\SensitiveParameter] string $number): bool
    {
        $hash = $this->hash($number);

        return $hash !== null && (bool) DB::transaction(fn (): mixed => DB::scalar(
            'SELECT messaging.apply_sms_stop(?::uuid, ?)',
            [$caseId, $hash],
        ));
    }
}
