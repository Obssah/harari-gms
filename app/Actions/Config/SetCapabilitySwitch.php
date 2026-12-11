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
 * An administrator turns an AI capability on for one language, or off for
 * one language or for every language at once: the kill switch (D13; issue
 * #252; ADR-0012 rule 1; Q93). Turning one on needs a fresh step-up for
 * ai.capability_enable; turning one off never does.
 */
final class SetCapabilitySwitch
{
    public const STEP_UP_ACTION = 'ai.capability_enable';

    public const CAPABILITIES = ['category', 'office', 'duplicate', 'spam', 'redaction', 'language_hint', 'translation', 'transcription'];

    /**
     * @param  ?string  $locale  har, om, am or en; null turns the capability off for every language
     * @return int how many switches changed
     *
     * @throws FeatureChangeRefused|FeatureNotFound|FeatureLocked|StepUpRequired|InvalidArgumentException
     */
    public function handle(StaffUser $administrator, string $capability, ?string $locale, bool $enabled, string $reason, ?string $sourceIp = null): int
    {
        try {
            return StaffContext::run($administrator->id, fn (): int => (int) DB::scalar(
                'SELECT ai.set_capability_switch(?, ?, ?, ?, ?::inet)',
                [$capability, $locale, $enabled, $reason, $sourceIp],
            ));
        } catch (QueryException $e) {
            throw FeatureSwitchErrors::map($e, self::STEP_UP_ACTION);
        }
    }
}
