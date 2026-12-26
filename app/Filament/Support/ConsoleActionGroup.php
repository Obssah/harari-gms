<?php

namespace App\Filament\Support;

use Filament\Actions\ActionGroup;

/**
 * An action group whose actions are each shown or hidden by their own
 * rule alone (the case page's "More actions" menu; issue #1179).
 *
 * Filament asks a grouped action's group whether it is hidden, and a
 * plain group answers by asking its actions in turn until one is shown.
 * So mounting one action ran the other actions' visibility rules too,
 * and one of those could stop the request with "not found" when the case
 * had just gone out of the person's sight, where the action's own
 * dialog should stay open with the reason. Here the group's own flags
 * decide that question. Drawing the menu still leaves out a group with
 * no action to show, as before.
 */
final class ConsoleActionGroup extends ActionGroup
{
    protected function resolveIsHiddenInGroup(): bool
    {
        return (bool) $this->evaluate($this->isHidden) || ! $this->evaluate($this->isVisible);
    }

    protected function resolveIsHidden(): bool
    {
        if ($this->baseIsHidden()) {
            return true;
        }

        foreach ($this->getActions() as $action) {
            $hidden = $action instanceof ActionGroup ? $action->isHidden() : $action->isHiddenInGroup();
            if (! $hidden) {
                return false;
            }
        }

        return true;
    }
}
