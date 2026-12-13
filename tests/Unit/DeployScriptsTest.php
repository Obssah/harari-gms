<?php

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
