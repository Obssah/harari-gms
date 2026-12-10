<?php

namespace App\Domain\Sla;

use Carbon\CarbonImmutable;

/**
 * SLA health of a running clock (SLA design §1.3). Staff see it; citizens
 * never do (§8).
 */
enum SlaHealth: string
{
    case OnTrack = 'on_track';
    case AtRisk = 'at_risk';
    case Breached = 'breached';

    public const AT_RISK_PCT = 75;

    /**
     * Paused time is left out of the time used, so a pause never brings a
     * case nearer to "at risk".
     *
     * @param  list<Pause>  $pauses
     */
    public static function of(
        CarbonImmutable $startedAt,
        Deadline $deadline,
        CarbonImmutable $now,
        array $pauses = [],
        int $atRiskPct = self::AT_RISK_PCT,
    ): self {
        if ($now->greaterThan($deadline->due)) {
            return self::Breached;
        }

        $allowed = $deadline->base->getTimestamp() - $startedAt->getTimestamp();
        $used = $now->getTimestamp() - $startedAt->getTimestamp()
            - DeadlineCalculator::pausedSeconds($pauses, $startedAt, $now);

        return $allowed > 0 && $used * 100 >= $allowed * $atRiskPct ? self::AtRisk : self::OnTrack;
    }
}
