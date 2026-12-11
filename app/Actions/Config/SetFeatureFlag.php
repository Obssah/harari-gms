<?php

namespace App\Actions\Config;

use App\Domain\Config\FeatureChangeRefused;
use App\Domain\Config\FeatureLocked;
use App\Domain\Config\FeatureNotFound;
use App\Models\StaffUser;
use App\Support\Auth\StepUpRequired;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * An administrator turns a feature flag on or off, with a reason (D13;
 * issue #252; Q93). Turning one on needs a fresh step-up for
 * config.feature_enable; turning one off never does.
 */
final class SetFeatureFlag
{
    public const STEP_UP_ACTION = 'config.feature_enable';

    /**
     * @return bool false when the flag was already so
     *
     * @throws FeatureChangeRefused|FeatureNotFound|FeatureLocked|StepUpRequired|InvalidArgumentException
     */
    public function handle(StaffUser $administrator, string $key, bool $enabled, string $reason, ?string $sourceIp = null): bool
    {
        try {
            return StaffContext::run($administrator->id, fn (): bool => (bool) DB::scalar(
                'SELECT config.set_feature_flag(?, ?, ?, ?::inet)',
                [$key, $enabled, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw FeatureSwitchErrors::map($e, self::STEP_UP_ACTION);
        }
    }
}
