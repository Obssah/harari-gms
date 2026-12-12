<?php

namespace App\Filament\Support;

use App\Support\Auth\StepUpRequired;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use InvalidArgumentException;
use Throwable;

/**
 * Runs one change from a console action and says how it went: "Saved",
 * "Nothing changed", or "Not changed" with the reason. A refusal halts the
 * action, so the dialog stays open with what was typed (issue #410).
 *
 * Only the refusals an action names, a step-up that is missing and a
 * value the database will not keep are shown; anything else is a fault
 * and is thrown.
 */
final class ConsoleChange
{
    /**
     * @param  Closure(): (bool|int)  $change  false or 0 when nothing changed
     * @param  list<class-string<Throwable>>  $refusals
     */
    public static function run(Action $action, Closure $change, array $refusals): void
    {
        try {
            $changed = $change();
        } catch (Throwable $e) {
            if (! self::isRefusal($e, $refusals)) {
                throw $e;
            }

            Notification::make()->danger()->title(__('Not changed'))->body($e->getMessage())->send();
            $action->halt();

            return;
        }

        $saved = is_int($changed) ? $changed > 0 : $changed;

        Notification::make()->success()->title($saved ? __('Saved') : __('Nothing changed'))->send();
    }

    /** @param  list<class-string<Throwable>>  $refusals */
    private static function isRefusal(Throwable $e, array $refusals): bool
    {
        foreach ([InvalidArgumentException::class, StepUpRequired::class, ...$refusals] as $class) {
            if ($e instanceof $class) {
                return true;
            }
        }

        return false;
    }
}
