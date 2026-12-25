<?php

namespace App\Console\Commands;

use App\Actions\Demo\FillDemoData;
use App\Domain\Access\DemoDataRefused;
use App\Support\Auth\DemoMode;
use Illuminate\Console\Command;

/**
 * Demo data on a staging installation (ADR-0048; issue #1165): the demo
 * staff work the test cases through a spread of states, add the demo
 * categories and, with --more, file new test grievances at the desk, all
 * through the staff pages' own actions (FillDemoData). Run with the staff
 * site's settings (staff.env), after gms:demo-staff.
 *
 * Safe to run again: a case past a step is left as it is. It refuses on
 * a production installation. It never prints an address, a phone number,
 * a secret or a code.
 */
final class DemoData extends Command
{
    protected $signature = 'gms:demo-data
        {--more= : Also file new test grievances at the intake desk, as the demo intake clerk: how many (5 when no number is given)}
        {--yes : Go ahead without asking, for a non-interactive run}';

    protected $description = 'Fill a staging installation with demo case work by the demo staff, through the staff pages\' actions (run with staff.env, after gms:demo-staff; ADR-0048).';

    public function handle(): int
    {
        if (! DemoMode::allowedHere()) {
            $this->error('Demo data is for a staging installation only. This installation is '.app()->environment().'.');

            return self::FAILURE;
        }

        $more = $this->more();
        if ($more === null) {
            $this->error('--more takes a number of grievances from 1 to '.FillDemoData::MORE_MAX.'.');

            return self::FAILURE;
        }

        $demo = $this->laravel->make(FillDemoData::class);

        try {
            $demo->ready();
        } catch (DemoDataRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line('The demo staff work the test cases as on the staff pages: each change is checked and audited, and messages, requests and decisions queue the usual notices to the filers.');
        if ($more > 0) {
            $this->line("The demo intake clerk then files {$more} new test grievance(s) at the desk.");
        }
        if (! $this->option('yes') && ! $this->confirm('Add the demo data on this staging installation?')) {
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $done = $demo->handle($more);
        } catch (DemoDataRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Category', 'Name', 'Office', 'Outcome'], array_map(
            fn (array $category): array => [$category['key'], $category['name'], $category['office'] ?? '-', $category['outcome']],
            $done['categories'],
        ));

        if ($done['cases'] === []) {
            $this->line('No test case with a plan is in the demo staff\'s queues.');
        } else {
            $this->table(['Case', 'From', 'To', 'What was done'], array_map(fn (array $case): array => [
                $case['reference'],
                $case['from'],
                $case['to'],
                ($case['steps'] === [] ? 'nothing to do' : implode(', ', $case['steps'])).($case['stopped'] === null ? '' : "; stopped at {$case['stopped']}"),
            ], $done['cases']));
        }

        if ($more > 0) {
            $this->line($done['filed'] === []
                ? 'No new test grievance was filed.'
                : 'Filed '.count($done['filed']).' new test grievance(s) at the desk: '.implode(', ', $done['filed']).'.');
            if ($done['filing_stopped'] !== null) {
                $this->error("Filing stopped: {$done['filing_stopped']}.");
            }
        }

        $this->line($done['facts'] === null
            ? 'The dashboards\' case facts are rebuilt by the worker each night. For the numbers now, run gms:analytics-refresh with the worker\'s settings (worker.env).'
            : "Rebuilt {$done['facts']} case facts for the dashboards.");

        return self::SUCCESS;
    }

    /** How many grievances --more files: none without it, 5 when it has no number, null for a wrong number. */
    private function more(): ?int
    {
        if (! $this->input->hasParameterOption('--more', true)) {
            return 0;
        }

        $value = $this->option('more');
        if ($value === null || $value === true) {
            return FillDemoData::MORE;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => FillDemoData::MORE_MAX]]);

        return is_int($number) ? $number : null;
    }
}
