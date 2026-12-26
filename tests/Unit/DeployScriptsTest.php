<?php

use Symfony\Component\Yaml\Yaml;

/*
| The deploy scripts (port-list.md part 8): valid bash, executable, and the
| smoke test only reads, so it can run against production.
*/

it('has deploy scripts that bash can parse', function (string $script) {
    $path = dirname(__DIR__, 2)."/scripts/deploy/{$script}";

    exec('bash -n '.escapeshellarg($path).' 2>&1', $output, $status);

    expect($status)->toBe(0, implode("\n", $output))
        ->and(is_executable($path))->toBeTrue("{$script} is executable");
})->with(['smoke.sh', 'pre-release.sh', 'release.sh', 'rollback.sh']);

it('only reads in the smoke test: no request body, no other method', function () {
    $lines = file(dirname(__DIR__, 2).'/scripts/deploy/smoke.sh', FILE_IGNORE_NEW_LINES) ?: [];
    $curl = array_values(array_filter($lines, fn (string $line): bool => str_contains($line, 'curl ')));

    expect($curl)->not->toBeEmpty();
    foreach ($curl as $line) {
        expect($line)->not->toMatch('/\s(-X|--request|-d|--data[a-z-]*|-F|--form|-T|--upload-file)\s/');
    }
});

it('deploys staging only from main after a green CI, and rolls back a failed release', function () {
    /** @var array<string, mixed> $workflow */
    $workflow = Yaml::parseFile(dirname(__DIR__, 2).'/.github/workflows/deploy-staging.yml');
    $on = $workflow['on'] ?? $workflow[true] ?? [];
    $job = $workflow['jobs']['deploy'];
    $steps = collect($job['steps']);
    $run = fn (string $name): string => (string) ($steps->firstWhere('name', $name)['run'] ?? '');

    // Never from a pull request or a push: only after CI on main, or by hand.
    expect(array_keys($on))->toBe(['workflow_run', 'workflow_dispatch'])
        ->and($on['workflow_run'])->toBe(['workflows' => ['CI'], 'types' => ['completed'], 'branches' => ['main']])
        ->and($job['if'])->toContain("vars.STAGING_HOST != ''")
        ->and($job['if'])->toContain("github.event.workflow_run.conclusion == 'success'")
        ->and($job['environment'])->toBe('staging')
        ->and($workflow['concurrency'])->toBe(['group' => 'deploy-staging', 'cancel-in-progress' => false])
        ->and($workflow['permissions'])->toBe(['contents' => 'read']);

    // The three scripts, in order, and the smoke test between the release and the rollback.
    expect($steps->pluck('name')->filter()->values()->all())->toBe([
        'Build the release', 'SSH key and known host', 'Prepare the release folder', 'Copy the release',
        'Release', 'Smoke test', 'Roll back', 'Forget the key',
    ])
        ->and($run('Prepare the release folder'))->toContain('< scripts/deploy/pre-release.sh')
        ->and($run('Release'))->toContain('scripts/deploy/release.sh $NAME')
        ->and($run('Smoke test'))->toContain('scripts/deploy/smoke.sh')
        ->and($run('Roll back'))->toContain('/current/scripts/deploy/rollback.sh')
        ->and($steps->firstWhere('name', 'Roll back')['if'])->toBe("failure() && steps.release.outcome == 'success'")
        ->and($run('Build the release'))->toContain('composer install --no-dev');

    // No settings file or storage leaves the runner.
    expect($run('Copy the release'))->toContain("--exclude='/.env*'")
        ->and($run('Copy the release'))->toContain('--exclude=/storage');
});

it('deploys the cPanel staging through the deploy-only key, which asks for nothing but deploy and rollback (ADR-0049)', function () {
    /** @var array<string, mixed> $workflow */
    $workflow = Yaml::parseFile(dirname(__DIR__, 2).'/.github/workflows/deploy-staging.yml');
    $job = $workflow['jobs']['deploy-cpanel'];
    $steps = collect($job['steps']);
    $run = fn (string $name): string => (string) ($steps->firstWhere('name', $name)['run'] ?? '');

    // The same guard as the job "deploy", behind its own switch.
    expect($job['if'])->toContain("vars.STAGING_CPANEL != ''")
        ->and($job['if'])->toContain("github.event.workflow_run.conclusion == 'success'")
        ->and($job['if'])->toContain("github.event.workflow_run.head_branch == 'main'")
        ->and($job['if'])->toContain('github.event.workflow_run.head_repository.full_name == github.repository')
        ->and($job['if'])->toContain("github.ref == 'refs/heads/main'")
        ->and($job['environment'])->toBe('staging');

    expect($steps->pluck('name')->filter()->values()->all())->toBe([
        'SSH key and known host', 'Release', 'Smoke test', 'Roll back', 'Forget the key',
    ])
        ->and($run('Release'))->toContain('ssh gms-staging deploy "$SHA"')
        ->and($run('Release'))->toContain('refs/heads/main')
        ->and($run('Roll back'))->toBe('ssh gms-staging rollback')
        ->and($steps->firstWhere('name', 'Roll back')['if'])->toBe("failure() && steps.release.outcome == 'success' && steps.release.outputs.skipped != 'yes'")
        ->and($run('Smoke test'))->toContain('scripts/deploy/smoke.sh')
        ->and($steps->firstWhere('name', 'Forget the key')['if'])->toBe('always()');

    // Every call to the server is one of the two requests; nothing is built or copied from the runner.
    $ssh = [];
    foreach ($steps as $step) {
        preg_match_all('/(?<![.\/])\bssh [^\n]*/', (string) ($step['run'] ?? ''), $found);
        $ssh = [...$ssh, ...$found[0]];
    }
    expect($ssh)->toBe(['ssh gms-staging deploy "$SHA" || status=$?', 'ssh gms-staging rollback'])
        ->and(json_encode($job))->not->toContain('rsync')
        ->and(json_encode($job))->not->toContain('bash -s');
});
