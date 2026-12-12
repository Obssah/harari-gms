<?php

namespace App\Filament\Admin\Pages\Concerns;

/**
 * An admin page whose table rows are read again after every action
 * (issue #432). Filament keeps the rows it read to find an action's
 * record and draws the table from them once the action is done, so
 * without this a change would show only on the next request. A page
 * that keeps its own read of the data drops it in
 * flushCachedTableRecords too.
 */
trait FreshTableRows
{
    /** @param  array<string, mixed>  $arguments */
    public function callMountedAction(array $arguments = []): mixed
    {
        try {
            return parent::callMountedAction($arguments);
        } finally {
            $this->flushCachedTableRecords();
        }
    }
}
