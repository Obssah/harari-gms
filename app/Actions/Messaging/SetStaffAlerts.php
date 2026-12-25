<?php

namespace App\Actions\Messaging;

use App\Actions\Cases\TransitionErrors;
use App\Domain\Cases\TransitionRefused;
use App\Models\StaffUser;
use App\Support\Auth\DemoMode;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sets how the signed-in person gets the content-free staff alert outside
 * the staff site (issue #200; notifications.md §6; Q68): SMS or email, a
 * daily digest or immediate alerts, in one of the four languages. SMS
 * needs an Ethiopian mobile number; email goes to the account address. A
 * null channel turns the alerts off. The rules are in access.set_staff_alerts.
 * A demo account (ADR-0048) gets no alerts: strangers share it.
 */
final class SetStaffAlerts
{
    /**
     * @param  'sms'|'email'|null  $channel
     * @param  'daily'|'immediate'|null  $cadence
     *
     * @throws TransitionRefused|InvalidArgumentException
     */
    public function handle(StaffUser $user, ?string $channel, ?string $cadence = null, ?string $locale = null, ?string $phone = null, ?string $sourceIp = null): void
    {
        if (DemoMode::isDemo($user)) {
            throw new InvalidArgumentException('A demo account gets no alerts outside the staff site.');
        }

        try {
            StaffContext::run($user->id, fn () => DB::select(
                'SELECT access.set_staff_alerts(?, ?, ?, ?, ?::inet)',
                [$channel, $cadence, $locale, $phone, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw TransitionErrors::map($e, 'set_staff_alerts');
        }
    }
}
