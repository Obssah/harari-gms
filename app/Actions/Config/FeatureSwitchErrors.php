<?php

namespace App\Actions\Config;

use App\Domain\Config\FeatureChangeRefused;
use App\Domain\Config\FeatureLocked;
use App\Domain\Config\FeatureNotFound;
use App\Support\Auth\StepUpRequired;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

/**
 * Turns what config.set_feature_flag and ai.set_capability_switch raise
 * into exceptions the D13 page can show (issue #252).
 */
final class FeatureSwitchErrors
{
    public static function map(QueryException $e, string $stepUpAction): Throwable
    {
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());

        return match ($e->getCode()) {
            '42501' => str_contains($message, 'step-up required')
                ? new StepUpRequired($stepUpAction, null)
                : new FeatureChangeRefused('Only an administrator changes flags and kill switches.', previous: $e),
            'P0002' => new FeatureNotFound('No such flag, capability or language.', previous: $e),
            '55000' => new FeatureLocked('This cannot be turned on from the staff site.', previous: $e),
            '22023', '23514', '23502' => new InvalidArgumentException(
                'A change needs on or off, one language to turn on, and a reason of 10 to 2000 characters.',
                previous: $e,
            ),
            default => $e,
        };
    }
}
