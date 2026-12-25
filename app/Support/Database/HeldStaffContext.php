<?php

namespace App\Support\Database;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The RLS context of a Livewire update on the staff site (issue #1151;
 * architecture.md §4.2).
 *
 * On a page request, SetStaffContext wraps the whole request in
 * StaffContext::run. A Livewire update is different: Livewire runs the
 * page's persistent middleware (SetStaffContext among them) on its own,
 * before it calls the component, and lets the pipeline end there. A
 * wrapped transaction then ended before the component ran, so every
 * button in both consoles ran without app.staff_id. Saving the
 * authenticator app was refused by the row policy on access.staff_users.
 *
 * So HoldStaffContextForLivewire puts the whole update inside around().
 * SetStaffContext then calls begin(), which opens the transaction and sets
 * app.staff_id for it (set_config(..., true), as StaffContext does), and
 * leaves it open. It ends with the update: committed, or rolled back for
 * an exception or a 5xx answer. Bound per request (AppServiceProvider), so
 * nothing outlives the update.
 */
final class HeldStaffContext
{
    private bool $holding = false;

    private ?string $staffId = null;

    private int $level = 0;

    /**
     * @param  Closure(): Response  $update
     */
    public function around(Closure $update): Response
    {
        $this->holding = true;
        $this->staffId = null;
        $this->level = DB::transactionLevel();

        try {
            $response = $update();
        } catch (Throwable $e) {
            $this->end(commit: false);

            throw $e;
        } finally {
            $this->holding = false;
        }

        $this->end(commit: $response->getStatusCode() < 500);

        return $response;
    }

    /**
     * Opens the staff context for the rest of the update, once. False when
     * no update is held: the caller wraps its own request instead.
     */
    public function begin(string $staffId): bool
    {
        if (! $this->holding) {
            return false;
        }

        if ($this->staffId === null) {
            DB::beginTransaction();
            DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);
            $this->staffId = $staffId;
        } elseif ($this->staffId !== $staffId) {
            throw new LogicException('One Livewire update cannot run for two staff members.');
        }

        return true;
    }

    private function end(bool $commit): void
    {
        if ($this->staffId === null) {
            return;
        }
        $this->staffId = null;

        if (! $commit) {
            DB::rollBack($this->level);

            return;
        }
        while (DB::transactionLevel() > $this->level) {
            DB::commit();
        }
    }
}
