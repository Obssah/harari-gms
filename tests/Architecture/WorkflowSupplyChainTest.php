<?php

/*
| The CI half of threat model TM-10.2 (issue #1044): a malicious dependency
| or a compromised CI must not get code in through the workflows. Each
| workflow in .github/workflows:
|   - starts from read-only rights, and never runs on pull_request_target,
|     which hands a fork's code the repository's secrets;
|   - deploys, on workflow_run, only a push to this repository's own main:
|     the trigger's "branches: [main]" matches a branch name, and a fork's
|     pull request can come from a branch named main too;
|   - installs packages only as the lockfiles say (composer install, npm ci),
|     never composer update or require, or npm install;
|   - takes each action at a version tag or a full commit, never a branch;
|   - pipes nothing it downloads into a shell.
| Dependabot watches the lockfiles (DependabotTest). SBOM, signed images and
| the in-country runner wait for hosting (Q15, Q22, Q30).
*/

use Symfony\Component\Yaml\Yaml;

/**
 * Each workflow, by file name, as parsed.
 *
 * @return array<string, array<mixed>>
 */
function wscWorkflows(): array
{
    $workflows = [];
    foreach (glob(dirname(__DIR__, 2).'/.github/workflows/*.yml') ?: [] as $file) {
        /** @var array<mixed> $parsed */
        $parsed = Yaml::parseFile($file);
        $workflows[basename($file)] = $parsed;
    }
    ksort($workflows);

    return $workflows;
}

/**
 * Every step of a workflow, across its jobs.
 *
 * @param  array<mixed>  $workflow
 * @return list<array<mixed>>
 */
function wscSteps(array $workflow): array
{
    $steps = [];
    foreach ((array) ($workflow['jobs'] ?? []) as $job) {
        foreach ((array) (is_array($job) ? ($job['steps'] ?? []) : []) as $step) {
            if (is_array($step)) {
                $steps[] = $step;
            }
        }
    }

    return $steps;
}

/**
 * Every shell command of every workflow, as "file: command".
 *
 * @return list<string>
 */
function wscCommands(): array
{
    $commands = [];
    foreach (wscWorkflows() as $file => $workflow) {
        foreach (wscSteps($workflow) as $step) {
            if (isset($step['run']) && is_string($step['run'])) {
                $commands[] = $file.': '.$step['run'];
            }
        }
    }

    return $commands;
}

it('reads the four workflows', function () {
    expect(array_keys(wscWorkflows()))->toBe(['ci.yml', 'deploy-staging.yml', 'release.yml', 'security-audit.yml']);
});

/**
 * The triggers of a workflow, by name.
 *
 * @param  array<mixed>  $workflow
 * @return list<string>
 */
function wscTriggers(array $workflow): array
{
    // YAML 1.1 reads a bare "on" as true.
    $triggers = $workflow['on'] ?? $workflow[true] ?? [];

    return array_values(array_map('strval', is_array($triggers) ? array_keys($triggers) : (array) $triggers));
}

it('starts every workflow from read-only rights, and never runs a fork\'s code with the secrets', function () {
    foreach (wscWorkflows() as $file => $workflow) {
        expect($workflow)->toHaveKey('permissions')
            ->and([$file => $workflow['permissions']])->toBe([$file => ['contents' => 'read']])
            ->and(wscTriggers($workflow))->not->toContain('pull_request_target');
    }
});

it('deploys on workflow_run only a push to this repository\'s own main, and by hand only main', function () {
    $guarded = 0;
    foreach (wscWorkflows() as $file => $workflow) {
        if (! in_array('workflow_run', wscTriggers($workflow), true)) {
            continue;
        }
        foreach ((array) ($workflow['jobs'] ?? []) as $name => $job) {
            $if = preg_replace('/\s+/', ' ', is_array($job) ? (string) ($job['if'] ?? '') : '');

            expect($if)->toContain("github.event.workflow_run.event == 'push'")
                ->and($if)->toContain('github.event.workflow_run.head_repository.full_name == github.repository')
                ->and($if)->toContain("github.event.workflow_run.head_branch == 'main'")
                ->and($if)->toContain("(github.event_name == 'workflow_dispatch' && github.ref == 'refs/heads/main')");
            $guarded++;
        }
    }

    // deploy-staging.yml: the job "deploy" and the job "deploy-cpanel" (ADR-0049).
    expect($guarded)->toBe(2);
});

it('installs packages only as the lockfiles say', function () {
    $commands = implode("\n", wscCommands());

    expect(is_file(dirname(__DIR__, 2).'/composer.lock'))->toBeTrue()
        ->and(is_file(dirname(__DIR__, 2).'/tests/prototype/package-lock.json'))->toBeTrue()
        ->and($commands)->toContain('composer install')
        ->and($commands)->toContain('npm ci')
        ->and($commands)->not->toMatch('/\bcomposer\s+(update|upgrade|require|u)\b/')
        ->and($commands)->not->toMatch('/\bnpm\s+(install|i|add|update)\b/')
        ->and($commands)->not->toMatch('/\byarn\b|\bpnpm\b/');
});

it('takes every outside action at a full commit, never a tag or a branch (issue #1046)', function () {
    $refs = [];
    foreach (wscWorkflows() as $file => $workflow) {
        foreach ((array) ($workflow['jobs'] ?? []) as $name => $job) {
            if (is_array($job) && isset($job['uses'])) {
                $refs[] = (string) $job['uses'];
            }
        }
        foreach (wscSteps($workflow) as $step) {
            if (isset($step['uses'])) {
                $refs[] = (string) $step['uses'];
            }
        }
    }

    expect($refs)->not->toBeEmpty();
    foreach ($refs as $ref) {
        expect(str_starts_with($ref, './') || preg_match('/^[\w.-]+\/[\w.\/-]+@[0-9a-f]{40}$/', $ref) === 1)
            ->toBeTrue("{$ref} is not pinned to a full commit");
    }
});

it('names the version beside every pinned commit, so a reader and Dependabot can see it', function () {
    $pinned = 0;
    foreach (glob(dirname(__DIR__, 2).'/.github/workflows/*.yml') ?: [] as $file) {
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\s*(-\s+)?uses:\s+[\w.-]+\/[\w.\/-]+@[0-9a-f]{40}\b/', $line) !== 1) {
                continue;
            }
            $pinned++;
            expect(preg_match('/@[0-9a-f]{40} # v\d+(\.\d+){0,2}$/', $line))
                ->toBe(1, basename($file).": {$line} has no '# vN' version comment");
        }
    }

    expect($pinned)->toBeGreaterThan(0);
});

it('pipes nothing it downloads into a shell', function () {
    foreach (wscCommands() as $command) {
        expect($command)->not->toMatch('/\b(curl|wget)\b[^\n|]*\|\s*(sudo\s+)?(ba|z|da)?sh\b/');
    }
});

it('checks for known vulnerabilities from the lockfile, on every change and every week', function () {
    $workflows = wscWorkflows();
    $runs = fn (string $file): string => implode("\n", array_map(
        fn (array $step): string => is_string($step['run'] ?? null) ? $step['run'] : '',
        wscSteps($workflows[$file]),
    ));

    expect($runs('ci.yml'))->toContain('composer audit')
        ->and($runs('security-audit.yml'))->toContain('composer audit --no-interaction --locked')
        ->and(wscTriggers($workflows['security-audit.yml']))->toContain('schedule');
});
