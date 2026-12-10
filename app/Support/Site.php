<?php

namespace App\Support;

use RuntimeException;

/**
 * The site or process this deployment runs as (ADR-0020).
 *
 * Only the citizen and staff sites serve HTTP routes beyond the health check;
 * each registers only its own routes, so a request for the other site's route
 * is a 404 (architecture.md §4.1, rule 7).
 */
enum Site: string
{
    case Citizen = 'citizen';
    case Staff = 'staff';
    case Worker = 'worker';
    case Sender = 'sender';
    case Scheduler = 'scheduler';

    /**
     * The configured site. Fails closed: a missing or unknown value throws.
     */
    public static function current(): self
    {
        $value = self::configured();

        if ($value === null || ($site = self::tryFrom($value)) === null) {
            throw new RuntimeException(
                'GMS_SITE must be one of: '.implode(', ', array_column(self::cases(), 'value')).'.'
            );
        }

        return $site;
    }

    /**
     * The configured site, or null when none is set. Only for console
     * commands that run outside a deployment, such as composer's package
     * discovery in CI; an unknown value still throws.
     */
    public static function currentOrNull(): ?self
    {
        return self::configured() === null ? null : self::current();
    }

    /**
     * The raw configured value; an empty value counts as none.
     */
    private static function configured(): ?string
    {
        $value = config('gms.site');

        if ($value === null || $value === '') {
            return null;
        }

        return is_string($value) ? $value : get_debug_type($value);
    }

    public function servesWeb(): bool
    {
        return $this === self::Citizen || $this === self::Staff;
    }

    /**
     * The route file this site registers, if it serves web pages.
     */
    public function routeFile(): ?string
    {
        return match ($this) {
            self::Citizen => base_path('routes/citizen.php'),
            self::Staff => base_path('routes/staff.php'),
            default => null,
        };
    }
}
