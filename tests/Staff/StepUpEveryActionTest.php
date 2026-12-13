<?php

use App\Support\Auth\StepUp;
use App\Support\Auth\StepUpRequired;
use Illuminate\Support\Facades\DB;

/*
| Step-up on every action (staff-console-map.md §8 item 6; issue #594;
| ADR-0023). The staff site asks for a fresh authenticator code with
| StepUpCode::grant, and the database spends the grant with
| access.use_step_up inside the action's own function. These tests read
| both sides: every action a page asks a code for is spent by the
| database under the same name and on the same kind of target (one case,
| or none), so a request that skips the page still needs the grant; every
| step-up the database spends is offered by a page; and each one fails
| without a grant and works once with one. Synthetic staff only.
*/

/**
 * Every StepUpCode::grant in the staff site's code, resolved:
 * name => list of where it is asked and whether it is for a case.
 *
 * @return array<string, list<array{at: string, case: bool}>>
 */
function sevAsked(): array
{
    $asked = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Filament'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());
        $calls = substr_count($source, 'StepUpCode::grant(');
        if ($calls === 0) {
            continue;
        }

        preg_match_all('/^use ([A-Za-z0-9_\\\\]+);$/m', $source, $uses);
        $classes = [];
        foreach ($uses[1] as $fqcn) {
            $classes[substr((string) strrchr('\\'.$fqcn, '\\'), 1)] = $fqcn;
        }

        preg_match_all('/StepUpCode::grant\(\$action, ([A-Za-z]+)::([A-Za-z_]+)(->stepUpAction\(\))?, (.+?), \$data\)/', $source, $found, PREG_SET_ORDER);
        expect(count($found))->toBe($calls, "every StepUpCode::grant in {$file->getFilename()} names its action as Class::CONSTANT");

        foreach ($found as [, $class, $member, $enum, $case]) {
            expect($classes)->toHaveKey($class);
            $name = $enum === '' ? constant($classes[$class].'::'.$member) : constant($classes[$class].'::'.$member)->stepUpAction();
            $asked[$name][] = ['at' => $file->getFilename(), 'case' => $case !== 'null'];
        }
    }
    ksort($asked);

    return $asked;
}

/**
 * Every grant the database spends, in the functions as they now stand:
 * name => whether it is spent on a case (true), on none (false), or on
 * a case or none (null).
 *
 * @return array<string, bool|null>
 */
function sevSpent(): array
{
    $spent = [];
    $bodies = DB::select(
        "SELECT p.prosrc FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
         WHERE n.nspname NOT IN ('pg_catalog', 'information_schema') AND p.proname <> 'use_step_up' AND p.prosrc LIKE '%use_step_up(%'",
    );
    foreach ($bodies as $body) {
        preg_match_all("/access\.use_step_up\('([a-z0-9_.]+)', ([^)]+)\)/", $body->prosrc, $found, PREG_SET_ORDER);
        foreach ($found as [, $name, $case]) {
            $spent[$name] = match (true) {
                $case === 'NULL' => false,
                $case === 'p_case_id' => null,
                default => true,
            };
        }
    }

    // The case state machine spends 'case.' || the action for each rule that needs it.
    foreach (DB::select('SELECT DISTINCT action FROM cases.transition_rules WHERE needs_step_up') as $rule) {
        $spent['case.'.$rule->action] = true;
    }
    ksort($spent);

    return $spent;
}

/** Runs $callback as gms_staff for $staffId, in a savepoint. */
function sevAs(string $staffId, Closure $callback): mixed
{
    return DB::transaction(function () use ($staffId, $callback) {
        DB::statement('SET LOCAL ROLE gms_staff');
        DB::select("SELECT set_config('app.staff_id', ?, true)", [$staffId]);

        try {
            return $callback();
        } finally {
            DB::statement('RESET ROLE');
        }
    });
}

const SEV_CASE = '00000000-0000-7000-8000-0000000005e1';
const SEV_OTHER_CASE = '00000000-0000-7000-8000-0000000005e2';

it('finds the step-ups on both sides', function () {
    expect(count(sevAsked()))->toBeGreaterThanOrEqual(25)
        ->and(count(sevSpent()))->toBeGreaterThanOrEqual(25)
        ->and(sevSpent())->toHaveKeys(['case.approve_resolution', 'case.merge_case', 'identity.unseal', 'audit.export']);
});

it('has the database spend every step-up a page asks for, on the same kind of target', function () {
    $spent = sevSpent();

    foreach (sevAsked() as $name => $places) {
        expect(array_key_exists($name, $spent))->toBeTrue("{$name} is asked for on ".implode(', ', array_column($places, 'at')).' but no database function spends it');
        foreach ($places as $place) {
            if ($spent[$name] !== null) {
                expect($place['case'])->toBe($spent[$name], "{$name} on {$place['at']}: asked ".($place['case'] ? 'for a case' : 'for no case').', spent '.($spent[$name] ? 'on a case' : 'on none'));
            }
        }
    }
});

it('offers on a page every step-up the database spends', function () {
    expect(array_keys(sevSpent()))->toBe(array_keys(sevAsked()));
});

it('refuses each step-up without a grant, or with a grant for another action or case, and lets a grant work once', function () {
    $spent = sevSpent();
    $names = array_keys($spent);
    foreach ($names as $i => $name) {
        // A new person each time, so no grant is left over from the last name.
        $staff = $this->staff("Staff Sev {$i}");
        $spend = fn (string $name, ?string $case) => sevAs($staff, fn () => StepUp::consume($name, $case));
        $grant = fn (string $name, ?string $case) => sevAs($staff, fn () => DB::scalar('SELECT access.record_step_up(?, ?::uuid)', [$name, $case]));
        $case = $spent[$name] === false ? null : SEV_CASE;
        $other = $names[($i + 1) % count($names)];

        expect(fn () => $spend($name, $case))->toThrow(StepUpRequired::class);

        $grant($other, $case);
        expect(fn () => $spend($name, $case))->toThrow(StepUpRequired::class);

        if ($case !== null) {
            $grant($name, SEV_OTHER_CASE);
            expect(fn () => $spend($name, $case))->toThrow(StepUpRequired::class);
        }

        $grant($name, $case);
        expect($spend($name, $case))->toBeString()
            ->and(fn () => $spend($name, $case))->toThrow(StepUpRequired::class);
    }
});

it('refuses a grant more than five minutes old, for each step-up', function () {
    $staff = $this->staff('Staff Sev Late');

    foreach (sevSpent() as $name => $onCase) {
        $case = $onCase === false ? null : SEV_CASE;
        sevAs($staff, fn () => DB::scalar('SELECT access.record_step_up(?, ?::uuid)', [$name, $case]));
        DB::update("UPDATE access.step_up_grants SET granted_at = granted_at - interval '301 seconds', expires_at = expires_at - interval '301 seconds' WHERE staff_user_id = ? AND action = ?", [$staff, $name]);

        expect(fn () => sevAs($staff, fn () => StepUp::consume($name, $case)))->toThrow(StepUpRequired::class);
    }
});
