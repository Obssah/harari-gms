<?php

namespace App\Console\Commands;

use App\Actions\Access\CreateDemoStaff;
use App\Domain\Access\DemoStaffRefused;
use App\Support\Auth\DemoMode;
use Illuminate\Console\Command;

/**
 * Demo staff on a staging installation (ADR-0048): one synthetic account
 * per staff role, never an administrator. Run with the migrator's settings
 * (migrator.env). With GMS_DEMO_SIGN_IN=true in the staff site's settings,
 * the staff sign-in page then shows a "Demo sign-in" button per account.
 *
 * Safe to run again: accounts that exist are left alone, and removed ones
 * come back. --remove disables every demo account and ends its roles. It
 * refuses on a production installation; removing works anywhere.
 */
final class DemoStaff extends Command
{
    protected $signature = 'gms:demo-staff
        {--remove : Disable every demo account and end its roles}
        {--yes : Go ahead without asking, for a non-interactive run}';

    protected $description = 'Make the staging demo staff, one per staff role, never an administrator (run with migrator.env; ADR-0048).';

    public function handle(CreateDemoStaff $demo): int
    {
        if ($this->option('remove')) {
            return $this->remove($demo);
        }

        if (! DemoMode::allowedHere()) {
            $this->error('Demo staff are for a staging installation only. This installation is '.app()->environment().'.');

            return self::FAILURE;
        }

        $this->line('This makes '.count(DemoMode::roster()).' demo staff accounts. Anyone who opens the staff sign-in page can use them while GMS_DEMO_SIGN_IN is on.');
        if (! $this->option('yes') && ! $this->confirm('Make the demo staff on this staging installation?')) {
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $done = $demo->handle();
        } catch (DemoStaffRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Demo key', 'Name', 'Outcome'], array_map(fn (array $d): array => [$d['key'], $d['name'], $d['outcome']], $done));
        $this->line(DemoMode::enabled()
            ? 'Demo sign-in is on for this process. The staff sign-in page shows a button per account.'
            : 'Set GMS_DEMO_SIGN_IN=true in the staff site\'s settings (staff.env) to show the buttons on the sign-in page.');

        return self::SUCCESS;
    }

    private function remove(CreateDemoStaff $demo): int
    {
        if (! $this->option('yes') && ! $this->confirm('Disable every demo staff account and end its roles?')) {
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $ended = $demo->remove();
        } catch (DemoStaffRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Disabled {$ended} demo staff account(s). Their sessions end at their next request.");

        return self::SUCCESS;
    }
}
