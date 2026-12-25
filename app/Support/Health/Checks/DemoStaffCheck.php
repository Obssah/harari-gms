<?php

namespace App\Support\Health\Checks;

use Illuminate\Support\Facades\DB;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Demo staff never belong on a production installation (ADR-0048): the
 * staging-only accounts of gms:demo-staff sign in without a password.
 * The application refuses to make them or sign them in on production;
 * this check fails if one is there anyway, for instance in a copy of a
 * staging database. Elsewhere it passes without reading the database.
 */
final class DemoStaffCheck extends Check
{
    public function run(): Result
    {
        $production = app()->isProduction();

        return self::evaluate($production && (bool) DB::scalar('SELECT access.demo_staff_present()'), $production);
    }

    public static function evaluate(bool $present, bool $production): Result
    {
        $result = Result::make()->meta(['production' => $production, 'demo_staff' => $present]);

        if (! $production) {
            return $result->shortSummary('not production')->ok();
        }

        return $present
            ? $result->shortSummary('demo staff')->failed('A production installation holds active demo staff accounts (ADR-0048). Disable them now: php artisan gms:demo-staff --remove, with the migrator\'s settings.')
            : $result->shortSummary('none')->ok();
    }
}
