<?php

namespace App\Actions\Citizen;

use Illuminate\Support\Facades\DB;

/**
 * The D13 flags the citizen site obeys (Q93; issue #965), through
 * citizen.feature_enabled: only the locale, intake, citizen and public
 * flags can be on here, and an unknown flag is off. All are off at launch
 * until an administrator turns one on, with a reason and a fresh step-up.
 *
 * - public.statistics: the statistics page and GET /api/v1/statistics
 *   (screen A28), and the links to the page.
 * - citizen.fayda_sign_in: sign-in with Fayda (screen A05), which counts
 *   as not set up while the flag is off.
 * - intake.voice_notes: citizen.add_evidence itself refuses a voice note
 *   while it is off (#963); the case page shows the recorder only while it
 *   is on (screen A16; ADR-0038; issue #971).
 * - channel.sms_inbound: the SMS aggregator's webhook, POST
 *   /api/v1/sms/inbound, which is a 404 while it is off (ADR-0036 part a;
 *   issue #1010).
 */
final class CitizenFlags
{
    public const STATISTICS = 'public.statistics';

    public const FAYDA_SIGN_IN = 'citizen.fayda_sign_in';

    public const VOICE_NOTES = 'intake.voice_notes';

    public const SMS_INBOUND = 'channel.sms_inbound';

    public function on(string $key): bool
    {
        return DB::scalar('SELECT citizen.feature_enabled(?)', [$key]) === true;
    }
}
